<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Bible\BibleService;
use OCA\TelegramPlaner\Bible\Reference;
use OCA\TelegramPlaner\Db\Collection;
use OCA\TelegramPlaner\Db\CollectionMapper;
use OCA\TelegramPlaner\Db\ItemMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Bausteine eines Posts: Vers aus einer Versliste und Eintrag aus einer Zufallssammlung.
 */
class BlockService {
	public const VERSE_MODES = [
		'day' => 'Vers des Tages',
		'week' => 'Vers der Woche',
		'sequence' => 'Der Reihe nach',
		'shuffle' => 'Zufällig, ohne Wiederholung',
		'random' => 'Zufällig',
		'memory' => 'Merkvers der Woche (Mo/Di ganz, Mi/Do mit Lücken, Fr–So nur der Anfang)',
	];
	public const POOL_MODES = [
		'shuffle' => 'Zufällig, ohne Wiederholung',
		'random' => 'Zufällig',
		'sequence' => 'Der Reihe nach',
	];

	/** Platzhalter, die einen Vers aus der Versliste des Posts brauchen */
	public const VERSE_PATTERN = '/\{vers2?(?:_text|_stelle|_uebersetzung|_luecken|_anfang)?\}/';
	public const POOL_PATTERN = '/\{zufall\}/';

	public function __construct(
		private CollectionMapper $collections,
		private ItemMapper $items,
		private CollectionService $collectionService,
		private BibleService $bible,
	) {
	}

	/**
	 * Vers und Zufallseintrag für einen Termin wählen.
	 * Beim Senden führen Fehler (leere Liste, Ordner fehlt) zu einer Ausnahme,
	 * in der Vorschau zu einem Hinweis.
	 *
	 * @throws ValidationException
	 */
	public function select(Post $post, int $occurrence, string $timezone, bool $preview = false): BlockSelection {
		$sel = new BlockSelection();
		$rotation = $post->getRotationArray();
		$fail = static function (string $message) use ($preview, $sel): void {
			if (!$preview) {
				throw new ValidationException($message);
			}
			$sel->notes[] = $message;
		};

		$verseId = $post->getVerseCollectionId();
		if ($verseId !== null) {
			$collection = $this->collection($verseId);
			if ($collection === null || $collection->getKind() !== Collection::VERSES) {
				$fail('Die gewählte Versliste gibt es nicht mehr.');
			} else {
				$items = $this->items->findByCollection($verseId);
				if ($items === []) {
					$fail('Die Versliste „' . $collection->getName() . '“ ist leer.');
				} else {
					$mode = isset(self::VERSE_MODES[(string)$post->getVerseMode()]) ? (string)$post->getVerseMode() : 'day';
					$state = $rotation['verse'] ?? [];
					if (($state['c'] ?? null) !== $verseId) {
						$state = ['c' => $verseId];
					}
					$keys = array_map(static fn ($i) => 'i' . $i->getId(), $items);
					[$index, $state] = $this->pick($mode === 'memory' ? 'week' : $mode, $keys, $state, $occurrence, $timezone);
					$item = $items[$index];
					$sel->verse = [
						'reference' => (string)$item->getReference(),
						'text' => (string)$item->getText(),
						'translation' => $this->translationOf($collection, (bool)$item->getCustom()),
						'collection' => $collection->getName(),
						'itemId' => $item->getId(),
						'collectionId' => $verseId,
						'number' => $index + 1,
					];
					if ($item->getReference2() !== null && $item->getReference2() !== '') {
						$sel->verse += [
							'reference2' => (string)$item->getReference2(),
							'text2' => (string)$item->getText2(),
							'translation2' => $this->translationOf($collection, (bool)$item->getCustom2()),
						];
					}
					if ($mode === 'memory') {
						$weekday = (int)(new DateTimeImmutable('@' . $occurrence))->setTimezone(new DateTimeZone($timezone))->format('N');
						$sel->memoryStage = $weekday <= 2 ? 'full' : ($weekday <= 4 ? 'gaps' : 'start');
					}
					$sel->verseRandom = in_array($mode, ['shuffle', 'random'], true);
					$rotation['verse'] = $state;
				}
			}
		}

		$poolId = $post->getPoolCollectionId();
		if ($poolId !== null) {
			$collection = $this->collection($poolId);
			if ($collection === null || $collection->getKind() !== Collection::POOL) {
				$fail('Die gewählte Zufallssammlung gibt es nicht mehr.');
			} else {
				$entries = [];
				if ($collection->getSource() === Collection::SOURCE_FOLDER) {
					try {
						$entries = $this->collectionService->folderEntries($collection);
					} catch (ValidationException $e) {
						$fail('Zufallssammlung „' . $collection->getName() . '“: ' . $e->getMessage());
						$entries = null;
					}
				} else {
					foreach ($this->items->findByCollection($poolId) as $item) {
						$entries[] = ['key' => 'i' . $item->getId(), 'name' => '', 'text' => $item->getText(), 'file' => null];
					}
				}
				if ($entries === []) {
					$fail($collection->getSource() === Collection::SOURCE_FOLDER
						? 'Im Ordner der Zufallssammlung „' . $collection->getName() . '“ liegen keine Bilder, Videos oder Textdateien.'
						: 'Die Zufallssammlung „' . $collection->getName() . '“ ist leer.');
				} elseif ($entries !== null) {
					$mode = isset(self::POOL_MODES[(string)$post->getPoolMode()]) ? (string)$post->getPoolMode() : 'shuffle';
					$state = $rotation['pool'] ?? [];
					if (($state['c'] ?? null) !== $poolId) {
						$state = ['c' => $poolId];
					}
					[$index, $state] = $this->pick($mode, array_column($entries, 'key'), $state, $occurrence, $timezone);
					$sel->pool = $entries[$index] + ['collection' => $collection->getName()];
					$sel->poolRandom = $mode !== 'sequence';
					$rotation['pool'] = $state;
				}
			}
		}

		$sel->rotation = $rotation;
		return $sel;
	}

	/**
	 * Ersetzt Platzhalter der Bausteine; null = nicht zuständig.
	 */
	public function resolver(Post $post, BlockSelection $sel): callable {
		$html = $post->getParseMode() === 'HTML';
		return function (string $key, ?string $arg) use ($post, $sel, $html): ?string {
			if (!preg_match('/^vers(2)?(?:_(text|stelle|uebersetzung|luecken|anfang))?$/', $key, $m)) {
				if ($key === 'zufall') {
					// Texte der Sammlung dürfen im HTML-Modus Formatierungen enthalten
					return (string)($sel->pool['text'] ?? '');
				}
				return null;
			}
			$second = ($m[1] ?? '') === '2';
			$part = $m[2] ?? '';
			$verse = $arg !== null ? $this->fixedVerse($post, $arg) : $sel->verse;
			if ($verse === null) {
				return $arg !== null ? null : '';
			}
			$esc = static fn (string $t): string => $html ? TelegramHtml::escape($t) : $t;
			if ($second) {
				if (!isset($verse['reference2'])) {
					return '';
				}
				$verse = ['reference' => $verse['reference2'], 'text' => $verse['text2'], 'translation' => $verse['translation2']];
			}
			$stage = $arg === null ? ($sel->memoryStage ?? 'full') : 'full';
			switch ($part) {
				case 'stelle':
					return $esc($verse['reference']);
				case 'uebersetzung':
					return $esc($verse['translation']);
				case 'text':
					return self::memoryText($verse['text'], $stage, $html);
				case 'luecken':
					return self::memoryText($verse['text'], 'gaps', $html);
				case 'anfang':
					return self::memoryText($verse['text'], 'start', $html);
			}
			$out = self::memoryText($verse['text'], $stage, $html) . "\n— " . $esc(self::source($verse));
			if (!$second && isset($verse['reference2'])) {
				$out .= "\n\n" . self::memoryText($verse['text2'], $stage, $html) . "\n— "
					. $esc(self::source(['reference' => $verse['reference2'], 'translation' => $verse['translation2']]));
			}
			return $out;
		};
	}

	private static function source(array $verse): string {
		return $verse['reference'] . ($verse['translation'] !== '' ? ' (' . $verse['translation'] . ')' : '');
	}

	/**
	 * Merkvers: vollständig, mit Lücken (jedes zweite längere Wort; im HTML-Modus als antippbarer Spoiler)
	 * oder nur der Anfang.
	 */
	public static function memoryText(string $text, string $stage, bool $html): string {
		$esc = static fn (string $t): string => $html ? TelegramHtml::escape($t) : $t;
		if ($stage === 'start') {
			$words = preg_split('/\s+/u', trim($text)) ?: [];
			return $esc(implode(' ', array_slice($words, 0, 4))) . (count($words) > 4 ? ' …' : '');
		}
		if ($stage !== 'gaps') {
			return $esc($text);
		}
		$n = 0;
		return preg_replace_callback('/[\p{L}\p{N}]+(?:[\'’-][\p{L}]+)*|[^\p{L}\p{N}]+/u', static function (array $m) use (&$n, $html, $esc) {
			$word = $m[0];
			if (mb_strlen($word) <= 3 || !preg_match('/\p{L}/u', $word)) {
				return $esc($word);
			}
			$n++;
			if ($n % 2 === 1) {
				return $esc($word);
			}
			return $html ? '<tg-spoiler>' . $esc($word) . '</tg-spoiler>' : str_repeat('_', max(4, mb_strlen($word)));
		}, $text) ?? $esc($text);
	}

	/**
	 * Fester Vers per {vers:Joh 3,16}. Eigener Text (z. B. Schlachter 2000) hat Vorrang:
	 * zuerst aus der Versliste des Posts, dann aus jeder anderen Versliste; sonst Luther 1912.
	 *
	 * @return array{reference:string,text:string,translation:string,collection:string}|null
	 */
	public function fixedVerse(Post $post, string $input): ?array {
		$ref = Reference::parse($input);
		if ($ref === null) {
			return null;
		}
		$item = null;
		if ($post->getVerseCollectionId() !== null) {
			$item = $this->items->findByRefKey($post->getVerseCollectionId(), $ref->key());
		}
		if ($item === null || !$item->getCustom()) {
			$item = $this->items->findCustomByRefKey($ref->key()) ?? $item;
		}
		$collection = $item !== null ? $this->collection($item->getCollectionId()) : null;
		if ($item !== null && $collection !== null) {
			return [
				'reference' => $ref->label(),
				'text' => (string)$item->getText(),
				'translation' => $this->translationOf($collection, (bool)$item->getCustom()),
				'collection' => $collection->getName(),
			];
		}
		$text = $this->bible->text($ref);
		if ($text === null) {
			return null;
		}
		return [
			'reference' => $ref->label(),
			'text' => $text,
			'translation' => BibleService::label(BibleService::DEFAULT),
			'collection' => '',
		];
	}

	public static function formatVerse(array $verse): string {
		$out = $verse['text'] . "\n— " . self::source($verse);
		if (isset($verse['reference2'])) {
			$out .= "\n\n" . $verse['text2'] . "\n— " . self::source(['reference' => $verse['reference2'], 'translation' => $verse['translation2']]);
		}
		return $out;
	}

	/**
	 * Welcher Eintrag ist dran?
	 *
	 * @param string[] $keys
	 * @return array{0:int,1:array}
	 */
	public function pick(string $mode, array $keys, array $state, int $occurrence, string $timezone): array {
		$n = count($keys);
		$last = $state['last'] ?? null;
		$lastIndex = $last !== null ? array_search($last, $keys, true) : false;

		switch ($mode) {
			case 'day':
			case 'week':
				// Eintrag 1 am 1. Januar bzw. in Kalenderwoche 1; kürzere Listen beginnen von vorn
				$dt = (new DateTimeImmutable('@' . $occurrence))->setTimezone(new DateTimeZone($timezone));
				$index = $mode === 'day' ? ((int)$dt->format('z')) % $n : ((int)$dt->format('W') - 1) % $n;
				break;
			case 'sequence':
				if ($lastIndex !== false) {
					$index = ($lastIndex + 1) % $n;
				} else {
					$index = ((int)($state['pos'] ?? 0)) % $n;
				}
				$state['pos'] = ($index + 1) % $n;
				break;
			case 'random':
				$candidates = array_keys($keys);
				if ($n > 1 && $lastIndex !== false) {
					unset($candidates[$lastIndex]);
					$candidates = array_values($candidates);
				}
				$index = $candidates[random_int(0, count($candidates) - 1)];
				break;
			case 'shuffle':
			default:
				$used = array_flip(array_intersect((array)($state['used'] ?? []), $keys));
				$remaining = [];
				foreach ($keys as $i => $key) {
					if (!isset($used[$key])) {
						$remaining[] = $i;
					}
				}
				if ($remaining === []) {
					// Alle einmal gesendet: neue Runde, aber nicht zweimal hintereinander dasselbe
					$used = [];
					$remaining = array_keys($keys);
					if ($n > 1 && $lastIndex !== false) {
						unset($remaining[$lastIndex]);
						$remaining = array_values($remaining);
					}
				}
				$index = $remaining[random_int(0, count($remaining) - 1)];
				$used = array_keys($used);
				$used[] = $keys[$index];
				$state['used'] = $used;
				break;
		}
		$state['last'] = $keys[$index];
		return [$index, $state];
	}

	/**
	 * Bausteine für die Oberfläche: Beschreibung der Auswahl in der Vorschau.
	 */
	public function describe(BlockSelection $sel): array {
		$pool = null;
		if ($sel->pool !== null) {
			$file = $sel->pool['file'];
			$pool = [
				'name' => $sel->pool['name'],
				'text' => $sel->pool['text'],
				'fileId' => $file?->getId(),
				'fileName' => $file?->getName(),
				'mime' => $file?->getMimetype(),
				'collection' => $sel->pool['collection'],
				'random' => $sel->poolRandom,
			];
		}
		return [
			'verse' => $sel->verse === null ? null : $sel->verse + ['random' => $sel->verseRandom],
			'pool' => $pool,
			'notes' => $sel->notes,
		];
	}

	private function collection(int $id): ?Collection {
		try {
			return $this->collections->findById($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	private function translationOf(Collection $collection, bool $custom): string {
		if ($custom) {
			return (string)($collection->getTranslationLabel() ?? '');
		}
		return BibleService::label(BibleService::DEFAULT);
	}
}

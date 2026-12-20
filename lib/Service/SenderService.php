<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\Bible\RefLinker;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\Collection;
use OCA\TelegramPlaner\Db\CollectionMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Bereitet Posts auf und sendet sie über die Bot-API.
 */
class SenderService {
	public const CAPTION_LIMIT = 1024;
	public const TEXT_LIMIT = 4096;
	public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

	public function __construct(
		private TelegramClient $telegram,
		private ChannelService $channels,
		private ChannelMapper $channelMapper,
		private MediaService $media,
		private PlaceholderService $placeholders,
		private SettingsService $settings,
		private LocationResolver $locations,
		private BlockService $blocks,
		private RefLinker $refLinker,
		private ImageService $images,
		private ValuesService $values,
		private SeriesService $series,
		private CountdownService $countdown,
		private CollectionService $collectionService,
		private CollectionMapper $collectionMapper,
		private CalendarService $calendar,
		private LinkService $links,
		private Store $store,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	public function timezoneOf(Post $post): string {
		$schedule = $post->getScheduleArray();
		return (string)($schedule['timezone'] ?? $this->settings->getUserTimezone($post->getUserId()));
	}

	/**
	 * Vers und Zufallseintrag für diesen Termin wählen.
	 *
	 * @throws ValidationException
	 */
	public function selectBlocks(Post $post, int $occurrence, bool $preview = false): BlockSelection {
		return $this->blocks->select($post, $occurrence, $this->timezoneOf($post), $preview);
	}

	private function channelOf(Post $post): ?Channel {
		if ($post->getChannelId() === null) {
			return null;
		}
		try {
			return $this->channels->getById($post->getChannelId());
		} catch (NotFoundException) {
			return null;
		}
	}

	/** Ereignis des Posts (für {ereignis…} und {countdown:ereignis}). */
	public function eventOf(Post $post): ?array {
		if ($post->getEventId() === null) {
			return null;
		}
		return $this->store->one('tgp_events', ['id' => $post->getEventId()]);
	}

	/**
	 * Text so aufbereiten, wie er gesendet wird.
	 *
	 * @param int|null $now Zeitpunkt für Countdowns (Standard: Termin)
	 * @param bool $keepCountdown Countdown-Platzhalter stehen lassen (Vorlage für spätere Aktualisierungen)
	 */
	public function renderText(Post $post, int $occurrence, int $runNumber, ?BlockSelection $sel = null, ?int $now = null, bool $keepCountdown = false): string {
		$timezone = $this->timezoneOf($post);
		$location = $this->locations->forPost($post);
		$sel ??= new BlockSelection();
		$html = $post->getParseMode() === 'HTML';
		$channel = $this->channelOf($post);
		$event = $this->eventOf($post);
		$seriesInfo = $this->series->info($post);
		$resolvers = [
			$this->blocks->resolver($post, $sel),
			$this->series->resolver($seriesInfo, $html),
			$this->eventResolver($event, $html),
			$this->valuesResolver($channel, $html),
			$this->calendar->resolver($channel, $post, $occurrence, $timezone, $html),
		];
		$resolver = static function (string $key, ?string $arg) use ($resolvers): ?string {
			foreach ($resolvers as $r) {
				$value = $r($key, $arg);
				if ($value !== null) {
					return $value;
				}
			}
			return null;
		};

		// Ohne Platzhalter werden Zufallstext und Vers unten angehängt (beim Versbild steht der Vers im Bild)
		$content = (string)$post->getContent();
		$parts = [$content];
		if ($sel->pool !== null && !preg_match(BlockService::POOL_PATTERN, $content)) {
			$parts[] = '{zufall}';
		}
		if ($sel->verse !== null && !preg_match(BlockService::VERSE_PATTERN, $content) && !$this->verseImageEnabled($post)) {
			$parts[] = '{vers}';
		}
		if ($seriesInfo !== null && $seriesInfo['linkPrevious'] && $seriesInfo['previous'] !== null && !str_contains($content, '{vorheriger_teil}')) {
			$parts[] = '{vorheriger_teil}';
		}
		if ($channel !== null && $post->option('footer', true) !== false) {
			$footer = trim((string)$channel->option('footer', ''));
			if ($footer !== '') {
				$parts[] = $html ? $footer : TextTools::plain($footer);
			}
		}

		$rendered = [];
		foreach ($parts as $part) {
			$text = $this->placeholders->render($part, $occurrence, $timezone, $location, $runNumber, $resolver, $post->getUserId());
			$text = $html ? TelegramHtml::sanitize($text) : trim($text);
			if ($text !== '') {
				$rendered[] = $text;
			}
		}
		$text = implode("\n\n", $rendered);

		if ($html && $this->linkRefsEnabled($post, $channel)) {
			$text = $this->refLinker->link($text, (string)($channel?->option('linkTarget') ?: 'bibleserver:SLT'));
		}
		if (!$keepCountdown && CountdownService::has($text)) {
			$text = $this->countdown->apply($text, $now ?? $occurrence, $location, $timezone, $event !== null ? (int)$event['starts_at'] : null)['text'];
		}
		return $text;
	}

	public function textLength(Post $post, string $rendered): int {
		return $post->getParseMode() === 'HTML' ? TelegramHtml::visibleLength($rendered) : TelegramHtml::plainLength($rendered);
	}

	public function linkRefsEnabled(Post $post, ?Channel $channel): bool {
		$value = $post->option('linkRefs');
		if ($value !== null) {
			return (bool)$value;
		}
		return (bool)($channel?->option('linkRefs', false) ?? false);
	}

	public function verseImageEnabled(Post $post): bool {
		$vi = $post->option('verseImage');
		return is_array($vi) && !empty($vi['enabled']) && $post->getVerseCollectionId() !== null;
	}

	/**
	 * Knöpfe unter der Nachricht: zuerst die des Posts, dann die der Kanal-Fußzeile.
	 */
	public function replyMarkup(Post $post, ?Channel $channel, bool $track = false): ?array {
		$rows = [];
		$track = $track && $channel !== null && $this->links->enabled($channel);
		$add = function (array $buttons) use (&$rows, $track, $post, $channel): void {
			$row = [];
			foreach ($buttons as $b) {
				$text = trim((string)($b['text'] ?? ''));
				$url = trim((string)($b['url'] ?? ''));
				if ($text === '' || !preg_match('#^(https?://|tg://)#i', $url)) {
					continue;
				}
				if (!empty($b['newRow']) && $row !== []) {
					$rows[] = $row;
					$row = [];
				}
				if ($track) {
					try {
						$url = $this->links->wrap($channel, $post->getId() !== null ? $post : null, $url, $text);
					} catch (\Throwable $e) {
						$this->logger->warning('Telegram-Planer: Klickzählung für einen Knopf nicht möglich: ' . $e->getMessage(), ['app' => 'telegramplaner']);
					}
				}
				$row[] = ['text' => mb_substr($text, 0, 64), 'url' => $url];
			}
			if ($row !== []) {
				$rows[] = $row;
			}
		};
		$own = $post->option('buttons');
		if (is_array($own)) {
			$add($own);
		}
		if ($channel !== null && $post->option('footer', true) !== false) {
			$footerButtons = $channel->option('footerButtons');
			if (is_array($footerButtons)) {
				$add($footerButtons);
			}
		}
		return $rows === [] ? null : ['inline_keyboard' => $rows];
	}

	/**
	 * Senden.
	 *
	 * @return array{messageId:?int,messageIds:int[],channel:Channel,note:?string,rotation:array,detail:?string,text:string,
	 *               kind:string,media:?array,chatId:string,poll:?array,live:?array,verse:?array}
	 * @throws TelegramException|ValidationException|NotFoundException
	 */
	public function send(Post $post, int $occurrence, int $runNumber): array {
		if ($post->getChannelId() === null) {
			throw new ValidationException('Dem Post ist kein Kanal zugeordnet.');
		}
		$channel = $this->channels->getById($post->getChannelId());
		$token = $this->channels->getToken($channel);
		$sel = $this->selectBlocks($post, $occurrence);
		$parseMode = $post->getParseMode() === 'HTML' ? 'HTML' : null;
		$markup = $this->replyMarkup($post, $channel, true);
		$base = [
			'chat_id' => $channel->getChatId(),
			'message_thread_id' => $channel->getThreadId(),
			'disable_notification' => (bool)$post->getSilent() ?: null,
			'protect_content' => (bool)$post->getProtect() ?: null,
		];
		$result = [
			'messageId' => null, 'messageIds' => [], 'channel' => $channel, 'note' => null, 'rotation' => $sel->rotation,
			'detail' => $sel->detail(), 'text' => '', 'kind' => 'message', 'media' => null, 'chatId' => $channel->getChatId(),
			'poll' => null, 'live' => null, 'verse' => $sel->verse,
		];

		if ($post->option('kind') === 'poll') {
			return $this->sendPoll($post, $occurrence, $runNumber, $sel, $token, $base, $markup, $result);
		}

		$template = $this->renderText($post, $occurrence, $runNumber, $sel, null, true);
		$now = time();
		$location = $this->locations->forPost($post);
		$event = $this->eventOf($post);
		$countdown = $this->countdown->apply($template, $now, $location, $this->timezoneOf($post), $event !== null ? (int)$event['starts_at'] : null);
		$text = $countdown['text'];
		$length = $text === '' ? 0 : $this->textLength($post, $text);
		$result['text'] = $text;

		$note = null;
		$upload = $this->mediaFor($post, $channel, $sel, $occurrence);
		$isCaption = false;
		$messageIds = [];

		if ($upload !== null) {
			$note = $upload['note'];
			$captionFits = $text !== '' && $length <= self::CAPTION_LIMIT;
			$params = $base;
			if ($captionFits) {
				$params['caption'] = $text;
				$params['parse_mode'] = $parseMode;
				$isCaption = true;
				$params['reply_markup'] = $markup;
			} elseif ($text === '') {
				$params['reply_markup'] = $markup;
			}
			try {
				$sent = $this->telegram->call($token, $upload['method'], $params, [
					$upload['field'] => ['stream' => $upload['stream'], 'filename' => $upload['filename']],
				]);
			} finally {
				if (is_resource($upload['stream'])) {
					fclose($upload['stream']);
				}
			}
			if (isset($sent['message_id'])) {
				$messageIds[] = (int)$sent['message_id'];
			}
			$result['media'] = $upload['info'];

			if ($text !== '' && !$captionFits) {
				$messageIds[] = $this->sendText($token, $base, $text, $length, $parseMode, (bool)$post->getDisablePreview(), $markup);
				$note = trim(($note ?? '') . ' Der Text war länger als 1024 Zeichen und wurde als eigene Nachricht nach der Datei gesendet.');
			}
		} else {
			if ($text === '') {
				throw new ValidationException('Der Post hat weder Text noch Datei.');
			}
			$messageIds[] = $this->sendText($token, $base, $text, $length, $parseMode, (bool)$post->getDisablePreview(), $markup);
		}
		$messageIds = array_values(array_filter($messageIds));
		$result['messageIds'] = $messageIds;
		$result['messageId'] = $messageIds[0] ?? null;

		if ($post->getPin() && $result['messageId'] !== null) {
			$note = $this->pin($channel, $token, $result['messageId'], (bool)$post->getSilent(), $note);
		}

		$live = $post->option('live');
		if (is_array($live) && !empty($live['enabled']) && $countdown['until'] !== null && $countdown['until'] > $now) {
			// die Nachricht mit dem Text (bei langer Bildunterschrift: die zweite Nachricht)
			$target = $isCaption || $upload === null ? $messageIds[0] ?? null : ($messageIds[1] ?? null);
			if ($target !== null) {
				$result['live'] = [
					'template' => $template,
					'caption' => $isCaption,
					'messageId' => $target,
					'until' => $countdown['until'],
					'interval' => max(5, min(1440, (int)($live['interval'] ?? 15))),
					'finalText' => trim((string)($live['finalText'] ?? '')),
					'parseMode' => $parseMode,
					'replyMarkup' => $markup,
					'disablePreview' => (bool)$post->getDisablePreview(),
				];
			}
		}
		$result['note'] = $note;
		return $result;
	}

	private function sendPoll(Post $post, int $occurrence, int $runNumber, BlockSelection $sel, string $token, array $base, ?array $markup, array $result): array {
		$poll = $post->option('poll');
		if (!is_array($poll)) {
			throw new ValidationException('Die Umfrage ist unvollständig.');
		}
		// Die Frage ohne Fußzeile; deren Knöpfe stehen trotzdem unter der Umfrage
		$probe = clone $post;
		$probe->setOptionsArray(array_merge($post->getOptionsArray(), ['footer' => false]));
		$question = trim(TextTools::plain($this->renderText($probe, $occurrence, $runNumber, $sel)));
		if ($question === '') {
			throw new ValidationException('Die Umfrage braucht eine Frage.');
		}
		$question = mb_substr($question, 0, 300);
		$options = array_values(array_filter(array_map(static fn ($o) => mb_substr(trim((string)$o), 0, 100), (array)($poll['options'] ?? [])), static fn ($o) => $o !== ''));
		if (count($options) < 2) {
			throw new ValidationException('Eine Umfrage braucht mindestens zwei Antworten.');
		}
		$quiz = !empty($poll['quiz']);
		$params = $base + [
			'question' => $question,
			'options' => array_map(static fn ($o) => ['text' => $o], array_slice($options, 0, 10)),
			'is_anonymous' => true,
			'type' => $quiz ? 'quiz' : 'regular',
			'allows_multiple_answers' => !$quiz && !empty($poll['multiple']) ? true : null,
			'correct_option_id' => $quiz ? max(0, min(count($options) - 1, (int)($poll['correct'] ?? 0))) : null,
			'explanation' => $quiz && trim((string)($poll['explanation'] ?? '')) !== '' ? mb_substr(trim((string)$poll['explanation']), 0, 200) : null,
			'reply_markup' => $markup,
		];
		$sent = $this->telegram->call($token, 'sendPoll', $params);
		$messageId = isset($sent['message_id']) ? (int)$sent['message_id'] : null;
		$result['kind'] = 'poll';
		$result['messageId'] = $messageId;
		$result['messageIds'] = $messageId !== null ? [$messageId] : [];
		$result['text'] = $question . "\n" . implode("\n", array_map(static fn ($o) => '☐ ' . $o, $options));
		$result['poll'] = [
			'id' => (string)($sent['poll']['id'] ?? ''),
			'question' => $question,
			'options' => $options,
			'quiz' => $quiz,
			'correct' => $quiz ? (int)$params['correct_option_id'] : null,
			'closeHours' => max(0, (int)($poll['closeHours'] ?? 0)),
			'counts' => array_map(static fn ($o) => (int)($o['voter_count'] ?? 0), (array)($sent['poll']['options'] ?? [])),
		];
		if ($post->getPin() && $messageId !== null) {
			$result['note'] = $this->pin($result['channel'], $token, $messageId, (bool)$post->getSilent(), null);
		}
		return $result;
	}

	/**
	 * Altes angepinntes Posting lösen (sofern vom Planer angepinnt) und das neue anpinnen.
	 */
	private function pin(Channel $channel, string $token, int $messageId, bool $silent, ?string $note): ?string {
		$state = $channel->getStateArray();
		$previous = isset($state['pinnedMessageId']) ? (int)$state['pinnedMessageId'] : null;
		if ($previous !== null && $previous !== $messageId && $channel->option('unpinPrevious', true) !== false) {
			try {
				$this->telegram->call($token, 'unpinChatMessage', ['chat_id' => $channel->getChatId(), 'message_id' => $previous]);
			} catch (TelegramException) {
				// Die alte Nachricht wurde vielleicht schon gelöst oder gelöscht.
			}
		}
		try {
			$this->telegram->call($token, 'pinChatMessage', [
				'chat_id' => $channel->getChatId(),
				'message_id' => $messageId,
				'disable_notification' => $silent,
			]);
			$this->channelMapper->mergeState($channel->getId(), ['pinnedMessageId' => $messageId]);
		} catch (TelegramException $e) {
			$note = trim(($note ?? '') . ' Gesendet, aber Anpinnen fehlgeschlagen: ' . $e->getMessage());
		}
		return $note;
	}

	/**
	 * Datei für diesen Termin: Versbild, Bild aus der Zufallssammlung oder feste Datei – jeweils mit Wasserzeichen.
	 *
	 * @return array{method:string,field:string,stream:resource,filename:string,note:?string,info:array}|null
	 * @throws ValidationException
	 */
	private function mediaFor(Post $post, Channel $channel, BlockSelection $sel, int $occurrence): ?array {
		$wm = $this->watermarkFor($post, $channel);

		if ($this->verseImageEnabled($post) && $sel->verse !== null) {
			$data = $this->verseImage($post, $sel->verse, $wm);
			$name = 'Versbild ' . str_replace([',', ' '], ['_', '_'], $sel->verse['reference']) . '.jpg';
			$this->saveCopy($post, $data, $name, $occurrence);
			return [
				'method' => 'sendPhoto', 'field' => 'photo', 'stream' => $this->stream($data), 'filename' => $name, 'note' => null,
				'info' => ['name' => $name, 'fileId' => null, 'owner' => null],
			];
		}

		$poolFile = $sel->pool['file'] ?? null;
		$file = null;
		$owner = $post->getMediaOwner() ?? $post->getUserId();
		if ($poolFile instanceof File) {
			$file = $poolFile;
			$owner = $this->poolOwner($post) ?? $owner;
		} elseif ($post->getMediaFileId() !== null || ($post->getMediaPath() !== null && $post->getMediaPath() !== '')) {
			$file = $this->media->resolve($owner, $post->getMediaFileId(), $post->getMediaPath());
		}
		if ($file === null) {
			return null;
		}
		$plan = $this->media->plan($file, $poolFile !== null ? 'auto' : (string)$post->getMediaType());
		$info = ['name' => $file->getName(), 'fileId' => $file->getId(), 'owner' => $owner];
		$mime = strtolower($file->getMimetype());
		if ($wm !== null && $plan['type'] === 'photo' && in_array($mime, self::PHOTO_MIMES, true)) {
			try {
				$data = $this->images->watermark((string)$file->getContent(), $mime, $wm);
				return [
					'method' => $plan['method'], 'field' => $plan['field'], 'stream' => $this->stream($data),
					'filename' => $file->getName(), 'note' => $plan['note'], 'info' => $info,
				];
			} catch (ValidationException $e) {
				$plan['note'] = trim(($plan['note'] ?? '') . ' Wasserzeichen nicht gesetzt: ' . $e->getMessage());
			}
		}
		$stream = $file->fopen('rb');
		if ($stream === false) {
			throw new ValidationException('Die Datei konnte nicht geöffnet werden.');
		}
		return [
			'method' => $plan['method'], 'field' => $plan['field'], 'stream' => $stream,
			'filename' => $file->getName(), 'note' => $plan['note'], 'info' => $info,
		];
	}

	private function poolOwner(Post $post): ?string {
		if ($post->getPoolCollectionId() === null) {
			return null;
		}
		try {
			return $this->collectionMapper->findById($post->getPoolCollectionId())->getUserId();
		} catch (\Throwable) {
			return null;
		}
	}

	public function watermarkFor(Post $post, ?Channel $channel): ?array {
		if ($channel === null || $post->option('watermark', true) === false) {
			return null;
		}
		$wm = $channel->option('watermark');
		return is_array($wm) && !empty($wm['owner']) && (!empty($wm['fileId']) || !empty($wm['path'])) ? $wm : null;
	}

	/**
	 * Versbild für einen gewählten Vers.
	 *
	 * @throws ValidationException
	 */
	public function verseImage(Post $post, array $verse, ?array $watermark): string {
		$style = (array)($post->option('verseImage') ?? []);
		$verses = [['text' => $verse['text'], 'reference' => $this->sourceLabel($verse['reference'], $verse['translation'], $style)]];
		if (isset($verse['reference2'])) {
			$verses[] = ['text' => $verse['text2'], 'reference' => $this->sourceLabel($verse['reference2'], $verse['translation2'], $style)];
		}
		return $this->images->verseImage($verses, $style, $this->background($style), $watermark);
	}

	private function sourceLabel(string $reference, string $translation, array $style): string {
		return ($style['translation'] ?? true) && $translation !== '' ? $reference . ' (' . $translation . ')' : $reference;
	}

	/** Zufälliges Hintergrundbild aus einer Ordner-Sammlung */
	private function background(array $style): ?File {
		$id = (int)($style['backgroundCollectionId'] ?? 0);
		if ($id < 1) {
			return null;
		}
		try {
			$collection = $this->collectionMapper->findById($id);
			if ($collection->getSource() !== Collection::SOURCE_FOLDER) {
				return null;
			}
			$images = array_values(array_filter(
				$this->collectionService->folderEntries($collection),
				static fn ($e) => $e['file'] instanceof File && str_starts_with(strtolower($e['file']->getMimetype()), 'image/'),
			));
			return $images === [] ? null : $images[random_int(0, count($images) - 1)]['file'];
		} catch (\Throwable) {
			return null;
		}
	}

	/** Kopie des Versbilds in den Dateien der Autorin/des Autors ablegen. */
	private function saveCopy(Post $post, string $data, string $name, int $occurrence): void {
		$folder = trim((string)(($post->option('verseImage') ?? [])['saveFolder'] ?? ''));
		if ($folder === '') {
			return;
		}
		try {
			$userFolder = $this->rootFolder->getUserFolder($post->getUserId());
			$path = trim($folder, '/');
			$target = $userFolder->nodeExists($path) ? $userFolder->get($path) : $userFolder->newFolder($path);
			$date = (new DateTimeImmutable('@' . $occurrence))->setTimezone(new DateTimeZone($this->timezoneOf($post)))->format('Y-m-d');
			$fileName = $date . ' ' . $name;
			if ($target->nodeExists($fileName)) {
				$target->get($fileName)->putContent($data);
			} else {
				$target->newFile($fileName, $data);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Versbild nicht gespeichert: ' . $e->getMessage(), ['app' => 'telegramplaner']);
		}
	}

	/** @return resource */
	private function stream(string $data) {
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $data);
		rewind($stream);
		return $stream;
	}

	private function eventResolver(?array $event, bool $html): callable {
		return static function (string $key, ?string $arg) use ($event, $html): ?string {
			if (!str_starts_with($key, 'ereignis')) {
				return null;
			}
			if ($event === null) {
				return '';
			}
			$tz = new DateTimeZone($event['timezone'] ?: 'Europe/Berlin');
			$dt = (new DateTimeImmutable('@' . (int)$event['starts_at']))->setTimezone($tz);
			$esc = static fn (string $t) => $html ? TelegramHtml::escape($t) : $t;
			$weekdays = [1 => 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
			$months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
			return match ($key) {
				'ereignis' => $esc((string)$event['title']),
				'ereignis_datum' => $dt->format('d.m.Y'),
				'ereignis_datum_lang' => $weekdays[(int)$dt->format('N')] . ', ' . $dt->format('j') . '. ' . $months[(int)$dt->format('n')] . ' ' . $dt->format('Y'),
				'ereignis_wochentag' => $weekdays[(int)$dt->format('N')],
				'ereignis_uhrzeit' => $dt->format('H:i'),
				'ereignis_ort' => $esc((string)($event['location'] ?? '')),
				'ereignis_link' => $esc((string)($event['link'] ?? '')),
				'ereignis_text' => $html ? (string)($event['description'] ?? '') : TextTools::plain((string)($event['description'] ?? '')),
				default => null,
			};
		};
	}

	private function valuesResolver(?Channel $channel, bool $html): callable {
		return function (string $key, ?string $arg) use ($channel, $html): ?string {
			if ($key !== 'wert' || $arg === null) {
				return null;
			}
			if ($channel === null) {
				return '';
			}
			$value = $this->values->forChannel($channel)[mb_strtolower(trim($arg))] ?? null;
			if ($value === null) {
				return null;
			}
			return $html ? TelegramHtml::escape($value) : $value;
		};
	}

	private function sendText(string $token, array $base, string $text, int $length, ?string $parseMode, bool $disablePreview, ?array $markup): ?int {
		if ($length > self::TEXT_LIMIT) {
			throw new ValidationException(sprintf('Der Text ist zu lang (%d von höchstens %d Zeichen).', $length, self::TEXT_LIMIT));
		}
		$params = $base + [
			'text' => $text,
			'parse_mode' => $parseMode,
			'reply_markup' => $markup,
		];
		if ($disablePreview) {
			$params['link_preview_options'] = ['is_disabled' => true];
		}
		$result = $this->telegram->call($token, 'sendMessage', $params);
		return isset($result['message_id']) ? (int)$result['message_id'] : null;
	}
}

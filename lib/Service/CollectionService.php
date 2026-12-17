<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Bible\BibleService;
use OCA\TelegramPlaner\Bible\Reference;
use OCA\TelegramPlaner\Db\Collection;
use OCA\TelegramPlaner\Db\CollectionMapper;
use OCA\TelegramPlaner\Db\Item;
use OCA\TelegramPlaner\Db\ItemMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IGroupManager;

/**
 * Sammlungen für alle Benutzer der App: Verslisten und Zufallssammlungen.
 * Sehen und verwenden dürfen alle, ändern nur, wer sie angelegt hat, und Administratoren.
 */
class CollectionService {
	public const MEDIA_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'video/mp4', 'video/quicktime'];
	private const TEXT_EXTENSIONS = ['txt', 'md'];
	private const MAX_ITEMS = 5000;

	public function __construct(
		private CollectionMapper $collections,
		private ItemMapper $items,
		private BibleService $bible,
		private IRootFolder $rootFolder,
		private IGroupManager $groupManager,
		private AccessService $access,
		private IDBConnection $db,
		private \OCA\TelegramPlaner\Db\Store $store,
	) {
	}

	/**
	 * @return Collection[]
	 */
	public function list(string $userId): array {
		$list = $this->collections->findAllCollections();
		foreach ($list as $c) {
			$this->decorate($c, $userId, true);
		}
		return $list;
	}

	/**
	 * @throws NotFoundException
	 */
	public function get(int $id): Collection {
		try {
			return $this->collections->findById($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Sammlung nicht gefunden.');
		}
	}

	/**
	 * Sammlung mit Einträgen (bei Ordnern: aktuelle Dateien).
	 *
	 * @throws NotFoundException
	 */
	public function details(int $id, string $userId): array {
		$c = $this->get($id);
		$this->decorate($c, $userId, false);
		$data = $c->jsonSerialize();
		if ($c->getSource() === Collection::SOURCE_FOLDER) {
			try {
				$data['entries'] = array_map(static fn (array $e) => [
					'key' => $e['key'],
					'name' => $e['name'],
					'text' => $e['text'],
					'fileId' => $e['file']?->getId(),
					'mime' => $e['file']?->getMimetype(),
				], $this->folderEntries($c));
				$data['folderError'] = null;
			} catch (ValidationException $e) {
				$data['entries'] = [];
				$data['folderError'] = $e->getMessage();
			}
		} else {
			$data['items'] = $this->items->findByCollection($id);
			if ($c->getKind() === Collection::VERSES) {
				[$data['itemStats'], $data['history']] = $this->history($id);
			}
		}
		return $data;
	}

	/**
	 * Versverlauf: wann welcher Vers gesendet wurde.
	 *
	 * @return array{0:array<int,array{count:int,last:int}>,1:array}
	 */
	private function history(int $collectionId): array {
		$stats = [];
		$rows = $this->store->select('tgp_verse_history', ['collection_id' => $collectionId], ['sent_at' => 'DESC']);
		foreach ($rows as $r) {
			$item = (int)$r['item_id'];
			$stats[$item] ??= ['count' => 0, 'last' => (int)$r['sent_at']];
			$stats[$item]['count']++;
		}
		$refs = [];
		foreach ($this->items->findByCollection($collectionId) as $item) {
			$refs[$item->getId()] = $item->getReference();
		}
		$recent = [];
		foreach (array_slice($rows, 0, 100) as $r) {
			$recent[] = [
				'itemId' => (int)$r['item_id'],
				'reference' => $refs[(int)$r['item_id']] ?? '(entfernt)',
				'postId' => $r['post_id'] !== null ? (int)$r['post_id'] : null,
				'postTitle' => (string)$r['post_title'],
				'sentAt' => (int)$r['sent_at'],
				'manual' => (bool)$r['manual'],
			];
		}
		return [$stats === [] ? new \stdClass() : $stats, $recent];
	}

	/**
	 * @throws ValidationException
	 */
	public function create(string $userId, array $data): Collection {
		$c = new Collection();
		$c->setUserId($userId);
		$kind = (string)($data['kind'] ?? '');
		if (!in_array($kind, [Collection::VERSES, Collection::POOL], true)) {
			throw new ValidationException('Unbekannte Art der Sammlung.');
		}
		$c->setKind($kind);
		$c->setSource($kind === Collection::VERSES ? Collection::SOURCE_LIST : (string)($data['source'] ?? Collection::SOURCE_LIST));
		$c->setPairs($kind === Collection::VERSES && !empty($data['pairs']));
		$c->setCreatedAt(time());
		$this->apply($c, $data, $userId);
		$c->setUpdatedAt(time());
		$c = $this->collections->insert($c);
		return $this->decorate($c, $userId, true);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function update(int $id, string $userId, array $data): Collection {
		$c = $this->editable($id, $userId);
		$this->apply($c, $data, $userId);
		$c->setUpdatedAt(time());
		return $this->decorate($this->collections->update($c), $userId, true);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function delete(int $id, string $userId): void {
		$c = $this->editable($id, $userId);
		$used = $this->collections->usageCount($id);
		if ($used > 0) {
			throw new ValidationException(sprintf('Die Sammlung wird noch von %d Post(s) verwendet. Bitte dort zuerst eine andere wählen.', $used));
		}
		$this->items->deleteByCollection($id);
		$this->collections->delete($c);
	}

	// ---- Einträge -------------------------------------------------------------

	/**
	 * Vers oder Text hinzufügen. Bei Versen ohne Text wird der Luther-1912-Text eingesetzt.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function addItem(int $id, string $userId, array $data): Item {
		$c = $this->editable($id, $userId);
		if ($c->getSource() === Collection::SOURCE_FOLDER) {
			throw new ValidationException('Diese Sammlung liest ihre Inhalte aus einem Ordner.');
		}
		if ($this->items->countByCollection($id) >= self::MAX_ITEMS) {
			throw new ValidationException('Die Sammlung ist voll (höchstens ' . self::MAX_ITEMS . ' Einträge).');
		}
		$item = new Item();
		$item->setCollectionId($id);
		$item->setPosition($this->items->maxPosition($id) + 1);
		$item->setCreatedAt(time());
		$this->applyItem($c, $item, $data, true);
		$item = $this->items->insert($item);
		$this->touch($c);
		return $item;
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function updateItem(int $id, int $itemId, string $userId, array $data): Item {
		$c = $this->editable($id, $userId);
		$item = $this->item($id, $itemId);
		$this->applyItem($c, $item, $data, false);
		$item = $this->items->update($item);
		$this->touch($c);
		return $item;
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function deleteItem(int $id, int $itemId, string $userId): void {
		$c = $this->editable($id, $userId);
		$this->items->delete($this->item($id, $itemId));
		$this->touch($c);
	}

	/**
	 * Reihenfolge zufällig mischen (bestimmt „Vers des Tages“ und „der Woche“).
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function shuffle(int $id, string $userId): void {
		$c = $this->editable($id, $userId);
		$items = $this->items->findByCollection($id);
		shuffle($items);
		$this->db->beginTransaction();
		try {
			foreach ($items as $pos => $item) {
				$this->items->setPosition($item->getId(), $pos + 1);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->touch($c);
	}

	/**
	 * Verse ohne eigenen Text neu aus Luther 1912 füllen.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function refill(int $id, string $userId): int {
		$c = $this->editable($id, $userId);
		$count = 0;
		foreach ($this->items->findByCollection($id) as $item) {
			if ($item->getCustom()) {
				continue;
			}
			$ref = Reference::parse((string)$item->getReference());
			$text = $ref !== null ? $this->bible->text($ref) : null;
			if ($text !== null && $text !== $item->getText()) {
				$item->setText($text);
				$this->items->update($item);
				$count++;
			}
			if ($item->getReference2() && !$item->getCustom2()) {
				$ref2 = Reference::parse((string)$item->getReference2());
				$text2 = $ref2 !== null ? $this->bible->text($ref2) : null;
				if ($text2 !== null && $text2 !== $item->getText2()) {
					$item->setText2($text2);
					$this->items->update($item);
				}
			}
		}
		$this->touch($c);
		return $count;
	}

	/**
	 * Verse aus einer Datei der eigenen Nextcloud importieren.
	 * Eine Zeile pro Vers: „Stelle“ oder „Stelle;Text“ (auch Tabulator oder „|“ als Trenner).
	 *
	 * @return array{added:int,updated:int,errors:string[]}
	 * @throws ValidationException|NotFoundException
	 */
	public function import(int $id, string $userId, string $path): array {
		$c = $this->editable($id, $userId);
		if ($c->getSource() === Collection::SOURCE_FOLDER) {
			throw new ValidationException('Diese Sammlung liest ihre Inhalte aus einem Ordner.');
		}
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get(ltrim($path, '/'));
		} catch (\Throwable) {
			throw new ValidationException('Die Datei „' . $path . '“ wurde nicht gefunden.');
		}
		if (!$node instanceof File || $node->getSize() > 2 * 1048576) {
			throw new ValidationException('Bitte eine Textdatei (TXT oder CSV, höchstens 2 MB) wählen.');
		}
		$content = self::toUtf8((string)$node->getContent());
		return $this->importText($c, $content);
	}

	/**
	 * @return array{added:int,updated:int,errors:string[]}
	 */
	public function importText(Collection $c, string $content): array {
		$content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
		$lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
		$existing = [];
		foreach ($this->items->findByCollection($c->getId()) as $item) {
			if ($item->getRefKey() !== null) {
				$existing[$item->getRefKey()] = $item;
			}
		}
		$position = $this->items->maxPosition($c->getId());
		$added = 0;
		$updated = 0;
		$errors = [];

		$this->db->beginTransaction();
		try {
			foreach ($lines as $no => $line) {
				$line = trim($line);
				if ($line === '' || str_starts_with($line, '#')) {
					continue;
				}
				[$first, $rest] = self::splitLine($line);
				if ($c->getKind() === Collection::POOL) {
					$item = new Item();
					$item->setCollectionId($c->getId());
					$item->setPosition(++$position);
					$item->setText(mb_substr(str_replace('\\n', "\n", $line), 0, 4000));
					$item->setCustom(true);
					$item->setCreatedAt(time());
					$this->items->insert($item);
					$added++;
					continue;
				}
				if ($c->getPairs() && ($pair = $this->pairLine($line)) !== null) {
					[$r1, $t1, $r2, $t2] = $pair;
					$key = $r1->key();
					$item = $existing[$key] ?? new Item();
					$isNew = $item->getId() === null;
					if ($isNew) {
						$item->setCollectionId($c->getId());
						$item->setPosition(++$position);
						$item->setCreatedAt(time());
					}
					try {
						$fields = ['reference' => $r1->label(), 'reference2' => $r2->label()];
						if ($t1 !== '' || $isNew) {
							$fields['text'] = $t1;
						}
						if ($t2 !== '' || $isNew) {
							$fields['text2'] = $t2;
						}
						$this->applyItem($c, $item, $fields, $isNew);
					} catch (ValidationException $e) {
						$errors[] = 'Zeile ' . ($no + 1) . ': ' . $e->getMessage();
						continue;
					}
					if ($isNew) {
						$existing[$key] = $this->items->insert($item);
						$added++;
					} else {
						$this->items->update($item);
						$updated++;
					}
					continue;
				}
				$ref = Reference::parse($first);
				if ($ref === null) {
					if ($no === 0 && preg_match('/stelle|referenz|vers/i', $first)) {
						continue;
					}
					$errors[] = 'Zeile ' . ($no + 1) . ': „' . mb_substr($first, 0, 40) . '“ ist keine Bibelstelle.';
					continue;
				}
				$text = trim($rest);
				$custom = $text !== '';
				if (!$custom) {
					$text = (string)$this->bible->text($ref);
					if ($text === '') {
						$errors[] = 'Zeile ' . ($no + 1) . ': ' . $ref->label() . ' gibt es nicht.';
						continue;
					}
				}
				if (isset($existing[$ref->key()])) {
					$item = $existing[$ref->key()];
					if ($custom) {
						$item->setText(mb_substr($text, 0, 4000));
						$item->setCustom(true);
						$this->items->update($item);
						$updated++;
					}
					continue;
				}
				$item = new Item();
				$item->setCollectionId($c->getId());
				$item->setPosition(++$position);
				$item->setReference($ref->label());
				$item->setRefKey($ref->key());
				$item->setText(mb_substr($text, 0, 4000));
				$item->setCustom($custom);
				$item->setCreatedAt(time());
				$existing[$ref->key()] = $this->items->insert($item);
				$added++;
				if ($added + count($existing) > self::MAX_ITEMS) {
					$errors[] = 'Abgebrochen: höchstens ' . self::MAX_ITEMS . ' Einträge.';
					break;
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->touch($c);
		return ['added' => $added, 'updated' => $updated, 'errors' => array_slice($errors, 0, 50)];
	}

	/**
	 * CSV für Tabellenprogramme (Semikolon, UTF-8 mit BOM).
	 *
	 * @throws NotFoundException
	 */
	public function export(int $id): array {
		$c = $this->get($id);
		$out = fopen('php://temp', 'w+');
		fwrite($out, "\xEF\xBB\xBF");
		if ($c->getPairs()) {
			fputcsv($out, ['Stelle', 'Text', 'Stelle 2', 'Text 2'], ';');
		} elseif ($c->getKind() === Collection::VERSES) {
			fputcsv($out, ['Stelle', 'Text', 'Quelle'], ';');
		} else {
			fputcsv($out, ['Text'], ';');
		}
		foreach ($this->items->findByCollection($id) as $item) {
			if ($c->getPairs()) {
				fputcsv($out, [$item->getReference(), $item->getText(), $item->getReference2(), $item->getText2()], ';');
			} elseif ($c->getKind() === Collection::VERSES) {
				fputcsv($out, [$item->getReference(), $item->getText(), $item->getCustom() ? ($c->getTranslationLabel() ?: 'eigener Text') : BibleService::label(BibleService::DEFAULT)], ';');
			} else {
				fputcsv($out, [$item->getText()], ';');
			}
		}
		rewind($out);
		$csv = (string)stream_get_contents($out);
		fclose($out);
		$name = preg_replace('/[^A-Za-z0-9ÄÖÜäöüß _-]/u', '', $c->getName()) ?: 'sammlung';
		return ['filename' => $name . '.csv', 'content' => $csv];
	}

	/**
	 * Startliste aus data/verses anlegen.
	 *
	 * @throws ValidationException
	 */
	public function createStarter(string $userId, string $which): Collection {
		$files = [
			'day' => ['vers-des-tages.txt', 'Vers des Tages'],
			'week' => ['vers-der-woche.txt', 'Vers der Woche'],
			'pairs' => ['doppelvers.txt', 'Doppelvers'],
		];
		if (!isset($files[$which])) {
			throw new ValidationException('Unbekannte Startliste.');
		}
		[$file, $name] = $files[$which];
		$c = $this->create($userId, ['kind' => Collection::VERSES, 'name' => $name, 'translationLabel' => '', 'pairs' => $which === 'pairs']);
		$content = (string)file_get_contents(dirname(__DIR__, 2) . '/data/verses/' . $file);
		$this->importText($c, $content);
		return $this->decorate($c, $userId, true);
	}

	public function lookup(string $reference): array {
		$ref = Reference::parse($reference);
		if ($ref === null) {
			throw new ValidationException('Das ist keine Bibelstelle. Beispiel: „Joh 3,16“ oder „Ps 23,1-3“.');
		}
		$text = $this->bible->text($ref);
		if ($text === null) {
			throw new ValidationException($ref->label() . ' gibt es in der Bibel nicht.');
		}
		return ['reference' => $ref->label(), 'text' => $text, 'translation' => BibleService::label(BibleService::DEFAULT)];
	}

	// ---- Ordner ---------------------------------------------------------------

	/**
	 * Einträge eines Ordners. Bild und Textdatei mit gleichem Namen bilden einen Eintrag
	 * („gruss.jpg“ + „gruss.txt“).
	 *
	 * @return array<array{key:string,name:string,text:?string,file:?File}>
	 * @throws ValidationException
	 */
	public function folderEntries(Collection $c): array {
		$folder = $this->folder($c);
		$groups = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if (!$node instanceof File || str_starts_with($node->getName(), '.')) {
				continue;
			}
			$name = $node->getName();
			$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
			$base = pathinfo($name, PATHINFO_FILENAME);
			if (in_array($ext, self::TEXT_EXTENSIONS, true)) {
				$groups[$base]['text'] = $node;
			} elseif (in_array(strtolower($node->getMimetype()), self::MEDIA_TYPES, true)) {
				$groups[$base]['media'] = $node;
			}
		}
		uksort($groups, 'strnatcasecmp');
		$entries = [];
		foreach ($groups as $base => $g) {
			$media = $g['media'] ?? null;
			$textFile = $g['text'] ?? null;
			$text = null;
			if ($textFile !== null && $textFile->getSize() <= 65536) {
				$text = trim(self::toUtf8((string)$textFile->getContent()));
			}
			$keyNode = $media ?? $textFile;
			$entries[] = [
				'key' => 'f' . $keyNode->getId(),
				'name' => (string)$base,
				'text' => $text !== '' ? $text : null,
				'file' => $media,
			];
		}
		return $entries;
	}

	/**
	 * @throws ValidationException
	 */
	private function folder(Collection $c): Folder {
		try {
			$userFolder = $this->rootFolder->getUserFolder($c->getUserId());
		} catch (\Throwable) {
			throw new ValidationException('Der Ordner gehört einem Benutzer, den es nicht mehr gibt.');
		}
		$node = null;
		if ($c->getFolderId() !== null) {
			$node = $userFolder->getFirstNodeById($c->getFolderId());
		}
		if ($node === null && $c->getFolderPath()) {
			try {
				$node = $userFolder->get(ltrim((string)$c->getFolderPath(), '/'));
			} catch (\Throwable) {
				$node = null;
			}
		}
		if (!$node instanceof Folder) {
			throw new ValidationException('Der Ordner „' . $c->getFolderPath() . '“ wurde nicht gefunden.');
		}
		return $node;
	}

	// ---- intern ---------------------------------------------------------------

	/**
	 * @throws NotFoundException|ValidationException
	 */
	private function editable(int $id, string $userId): Collection {
		$c = $this->get($id);
		if (!$this->canEdit($c, $userId)) {
			throw new ValidationException('Diese Sammlung kann nur ' . $this->access->displayName($c->getUserId()) . ' oder ein Administrator ändern.');
		}
		return $c;
	}

	public function canEdit(Collection $c, string $userId): bool {
		return $c->getUserId() === $userId || $this->groupManager->isAdmin($userId);
	}

	private function item(int $collectionId, int $itemId): Item {
		try {
			return $this->items->findInCollection($collectionId, $itemId);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Eintrag nicht gefunden.');
		}
	}

	private function touch(Collection $c): void {
		$c->setUpdatedAt(time());
		$this->collections->update($c);
	}

	private function apply(Collection $c, array $data, string $userId): void {
		$name = trim((string)($data['name'] ?? $c->getName() ?? ''));
		if ($name === '') {
			throw new ValidationException('Bitte einen Namen angeben.');
		}
		$c->setName(mb_substr($name, 0, 255));
		if (array_key_exists('translationLabel', $data)) {
			$label = trim((string)$data['translationLabel']);
			$c->setTranslationLabel($label !== '' ? mb_substr($label, 0, 120) : null);
		}
		if ($c->getKind() === Collection::POOL && array_key_exists('source', $data)) {
			$source = (string)$data['source'];
			if (!in_array($source, [Collection::SOURCE_LIST, Collection::SOURCE_FOLDER], true)) {
				throw new ValidationException('Unbekannte Quelle.');
			}
			$c->setSource($source);
		}
		if ($c->getSource() === Collection::SOURCE_FOLDER && (array_key_exists('folderPath', $data) || $c->getFolderPath() === null)) {
			$path = trim((string)($data['folderPath'] ?? ''));
			if ($path === '') {
				throw new ValidationException('Bitte einen Ordner wählen.');
			}
			// Der Ordner wird immer aus den Dateien der Person gelesen, der die Sammlung gehört
			if ($c->getUserId() !== $userId) {
				throw new ValidationException('Den Ordner kann nur ' . $this->access->displayName($c->getUserId()) . ' ändern.');
			}
			try {
				$node = $this->rootFolder->getUserFolder($userId)->get(ltrim($path, '/'));
			} catch (\Throwable) {
				$node = null;
			}
			if (!$node instanceof Folder) {
				throw new ValidationException('Der Ordner „' . $path . '“ wurde nicht gefunden.');
			}
			$c->setFolderPath('/' . ltrim($path, '/'));
			$c->setFolderId($node->getId());
		}
	}

	private function applyItem(Collection $c, Item $item, array $data, bool $isNew): void {
		if ($c->getKind() === Collection::POOL) {
			$text = trim((string)($data['text'] ?? $item->getText() ?? ''));
			if ($text === '') {
				throw new ValidationException('Bitte einen Text eingeben.');
			}
			$item->setText(mb_substr($text, 0, 4000));
			$item->setCustom(true);
			return;
		}

		if (array_key_exists('reference', $data) || $isNew) {
			$ref = Reference::parse((string)($data['reference'] ?? ''));
			if ($ref === null) {
				throw new ValidationException('Das ist keine Bibelstelle. Beispiel: „Joh 3,16“ oder „Ps 23,1-3“.');
			}
			$item->setReference($ref->label());
			$item->setRefKey($ref->key());
		} else {
			$ref = Reference::parse((string)$item->getReference());
		}

		if ($c->getPairs() || array_key_exists('reference2', $data)) {
			$this->applySecond($item, $data, $isNew);
		}

		$text = array_key_exists('text', $data) ? trim((string)$data['text']) : null;
		if ($text !== null && $text !== '') {
			$item->setText(mb_substr($text, 0, 4000));
			$item->setCustom(true);
		} elseif ($text === '' || $isNew || ($ref !== null && !$item->getCustom())) {
			// Leerer Text: wieder den mitgelieferten Bibeltext verwenden
			$bibleText = $ref !== null ? $this->bible->text($ref) : null;
			if ($bibleText === null) {
				throw new ValidationException(($ref?->label() ?? 'Diese Stelle') . ' gibt es nicht. Mit eigenem Text kann sie trotzdem gespeichert werden.');
			}
			$item->setText($bibleText);
			$item->setCustom(false);
		}
	}

	/**
	 * Zweiter Vers eines Doppelverses (Neues Testament).
	 *
	 * @throws ValidationException
	 */
	private function applySecond(Item $item, array $data, bool $isNew): void {
		if (array_key_exists('reference2', $data)) {
			$raw = trim((string)$data['reference2']);
			if ($raw === '') {
				$item->setReference2(null);
				$item->setRefKey2(null);
				$item->setText2(null);
				$item->setCustom2(false);
				return;
			}
			$ref = Reference::parse($raw);
			if ($ref === null) {
				throw new ValidationException('Die zweite Stelle ist keine Bibelstelle.');
			}
			$changed = $item->getRefKey2() !== $ref->key();
			$item->setReference2($ref->label());
			$item->setRefKey2($ref->key());
		} elseif ($item->getReference2() === null) {
			return;
		} else {
			$changed = false;
		}
		$ref = Reference::parse((string)$item->getReference2());
		$text = array_key_exists('text2', $data) ? trim((string)$data['text2']) : null;
		if ($text !== null && $text !== '') {
			$item->setText2(mb_substr($text, 0, 4000));
			$item->setCustom2(true);
		} elseif ($text === '' || $isNew || !$item->getCustom2() || $changed) {
			$bibleText = $ref !== null ? $this->bible->text($ref) : null;
			if ($bibleText === null) {
				throw new ValidationException(($ref?->label() ?? 'Die zweite Stelle') . ' gibt es nicht. Mit eigenem Text kann sie trotzdem gespeichert werden.');
			}
			$item->setText2($bibleText);
			$item->setCustom2(false);
		}
	}

	private function decorate(Collection $c, string $userId, bool $withCount): Collection {
		$extra = [
			'ownerName' => $this->access->displayName($c->getUserId()),
			'canEdit' => $this->canEdit($c, $userId),
			'usage' => $this->collections->usageCount($c->getId()),
		];
		if ($withCount) {
			if ($c->getSource() === Collection::SOURCE_FOLDER) {
				try {
					$extra['count'] = count($this->folderEntries($c));
				} catch (ValidationException) {
					$extra['count'] = 0;
				}
			} else {
				$extra['count'] = $this->items->countByCollection($c->getId());
			}
		}
		$c->setExtra($extra);
		return $c;
	}

	/**
	 * Doppelvers-Zeile: „Jes 7,14 | Mt 1,23“, „Jes 7,14;Mt 1,23“ oder „Jes 7,14;Text;Mt 1,23;Text“.
	 *
	 * @return array{0:Reference,1:string,2:Reference,3:string}|null
	 */
	private function pairLine(string $line): ?array {
		$sep = str_contains($line, "\t") ? "\t" : (str_contains($line, ';') ? ';' : '|');
		$cells = array_map('trim', str_getcsv($line, $sep, '"', ''));
		if (count($cells) === 2) {
			$a = Reference::parse($cells[0]);
			$b = Reference::parse($cells[1]);
			return $a !== null && $b !== null ? [$a, '', $b, ''] : null;
		}
		if (count($cells) >= 3) {
			$a = Reference::parse($cells[0]);
			if ($a === null) {
				return null;
			}
			$b = Reference::parse($cells[1]);
			if ($b !== null) {
				return [$a, '', $b, (string)($cells[2] ?? '')];
			}
			$b = Reference::parse($cells[2]);
			return $b !== null ? [$a, $cells[1], $b, (string)($cells[3] ?? '')] : null;
		}
		return null;
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private static function splitLine(string $line): array {
		foreach (["\t", ';', '|'] as $sep) {
			if (str_contains($line, $sep)) {
				$cells = str_getcsv($line, $sep, '"', '');
				$first = trim((string)array_shift($cells));
				return [$first, trim(implode($sep === "\t" ? ' ' : $sep, $cells))];
			}
		}
		return [$line, ''];
	}

	public static function toUtf8(string $text): string {
		if (mb_check_encoding($text, 'UTF-8')) {
			return $text;
		}
		return mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
	}
}

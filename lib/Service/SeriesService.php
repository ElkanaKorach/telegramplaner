<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Telegram\TelegramHtml;

/**
 * Reihen: Posts werden nach ihrem Termin nummeriert („Teil 3 von 8“) und verweisen auf den vorherigen Teil.
 */
class SeriesService {
	private const TABLE = 'tgp_series';

	public function __construct(
		private Store $store,
		private PostMapper $posts,
		private LogEntryMapper $log,
		private AccessService $access,
	) {
	}

	public function list(string $userId): array {
		$channelIds = $this->access->channelIds($userId);
		if ($channelIds === []) {
			return [];
		}
		$out = [];
		foreach ($this->store->select(self::TABLE, ['channel_id' => ['in', $channelIds]], ['name' => 'ASC']) as $row) {
			$out[] = $this->row($row);
		}
		return $out;
	}

	/**
	 * @throws ValidationException
	 */
	public function save(string $userId, array $data): array {
		$name = trim((string)($data['name'] ?? ''));
		if ($name === '') {
			throw new ValidationException('Bitte einen Namen für die Reihe angeben.');
		}
		$channelId = (int)($data['channelId'] ?? 0);
		if (!isset($this->access->rolesFor($userId)[$channelId])) {
			throw new ValidationException('Bitte einen Kanal wählen, in dem du mitarbeitest.');
		}
		$row = [
			'name' => mb_substr($name, 0, 255),
			'channel_id' => $channelId,
			'link_previous' => (bool)($data['linkPrevious'] ?? true),
		];
		$id = (int)($data['id'] ?? 0);
		if ($id > 0) {
			$this->get($id, $userId);
			$this->store->update(self::TABLE, ['id' => $id], $row);
		} else {
			$id = $this->store->insert(self::TABLE, $row + ['user_id' => $userId, 'created_at' => time()]);
		}
		return $this->row($this->store->one(self::TABLE, ['id' => $id]));
	}

	/**
	 * @throws NotFoundException
	 */
	public function delete(int $id, string $userId): void {
		$this->get($id, $userId);
		foreach ($this->posts->findBySeries($id) as $post) {
			$post->setSeriesId(null);
			$this->posts->update($post);
		}
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	/**
	 * @throws NotFoundException
	 */
	public function get(int $id, string $userId): array {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null || !isset($this->access->rolesFor($userId)[(int)$row['channel_id']])) {
			throw new NotFoundException('Reihe nicht gefunden.');
		}
		return $row;
	}

	public function exists(int $id): bool {
		return $this->store->one(self::TABLE, ['id' => $id]) !== null;
	}

	/**
	 * Nummer, Anzahl und vorheriger Teil eines Posts.
	 *
	 * @return array{name:string,number:int,total:int,linkPrevious:bool,previous:?array{title:string,link:?string}}|null
	 */
	public function info(Post $post): ?array {
		if ($post->getSeriesId() === null) {
			return null;
		}
		$series = $this->store->one(self::TABLE, ['id' => $post->getSeriesId()]);
		if ($series === null) {
			return null;
		}
		$members = $this->ordered($post->getSeriesId());
		$index = null;
		foreach ($members as $i => $p) {
			if ($p->getId() === $post->getId()) {
				$index = $i;
			}
		}
		if ($index === null) {
			$members[] = $post;
			$index = count($members) - 1;
		}
		$previous = null;
		if ($index > 0) {
			$prev = $members[$index - 1];
			$entry = $this->log->latestOk($prev->getId());
			$ids = $entry !== null ? (json_decode((string)$entry->getMessageIds(), true) ?: [$entry->getMessageId()]) : [];
			$previous = [
				'title' => $prev->getTitle(),
				'number' => $index,
				'link' => $entry !== null ? TextTools::messageLink($entry->getChatId(), isset($ids[0]) ? (int)$ids[0] : null) : null,
			];
		}
		return [
			'name' => (string)$series['name'],
			'number' => $index + 1,
			'total' => count($members),
			'linkPrevious' => (bool)$series['link_previous'],
			'previous' => $previous,
		];
	}

	/**
	 * Platzhalter {teil}, {teil_nr}, {teile}, {reihe}, {vorheriger_teil}.
	 */
	public function resolver(?array $info, bool $html): callable {
		return static function (string $key, ?string $arg) use ($info, $html): ?string {
			if (!in_array($key, ['teil', 'teil_nr', 'teile', 'reihe', 'vorheriger_teil'], true)) {
				return null;
			}
			if ($info === null) {
				return '';
			}
			$esc = static fn (string $t) => $html ? TelegramHtml::escape($t) : $t;
			return match ($key) {
				'teil' => 'Teil ' . $info['number'] . ' von ' . $info['total'],
				'teil_nr' => (string)$info['number'],
				'teile' => (string)$info['total'],
				'reihe' => $esc($info['name']),
				'vorheriger_teil' => self::previousLine($info, $html),
			};
		};
	}

	public static function previousLine(?array $info, bool $html): string {
		$prev = $info['previous'] ?? null;
		if ($prev === null) {
			return '';
		}
		$label = 'Teil ' . $prev['number'] . ': ' . $prev['title'];
		if ($html && $prev['link'] !== null) {
			return '← <a href="' . htmlspecialchars($prev['link'], ENT_QUOTES, 'UTF-8') . '">' . TelegramHtml::escape($label) . '</a>';
		}
		return '← ' . $label . ($prev['link'] !== null ? ' ' . $prev['link'] : '');
	}

	/**
	 * @return Post[] nach Termin sortiert
	 */
	private function ordered(int $seriesId): array {
		$members = $this->posts->findBySeries($seriesId);
		usort($members, static function (Post $a, Post $b) {
			$ka = $a->getLastRun() ?? $a->getNextRun() ?? PHP_INT_MAX;
			$kb = $b->getLastRun() ?? $b->getNextRun() ?? PHP_INT_MAX;
			return [$ka, $a->getId()] <=> [$kb, $b->getId()];
		});
		return $members;
	}

	private function row(array $row): array {
		return [
			'id' => (int)$row['id'],
			'name' => $row['name'],
			'channelId' => (int)$row['channel_id'],
			'linkPrevious' => (bool)$row['link_previous'],
			'ownerId' => $row['user_id'],
			'posts' => count($this->posts->findBySeries((int)$row['id'])),
		];
	}
}

<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<LogEntry>
 */
class LogEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tgp_log', LogEntry::class);
	}

	/**
	 * @return LogEntry[]
	 */
	public function findForUser(string $userId, int $limit = 50, int $offset = 0, ?int $postId = null, ?string $status = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($postId !== null) {
			$qb->andWhere($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)));
		}
		if ($status !== null && $status !== '') {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$this->search($qb, $query);
		$qb->orderBy('sent_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	public function countForUser(string $userId, ?int $postId = null, ?string $status = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($postId !== null) {
			$qb->andWhere($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)));
		}
		if ($status !== null && $status !== '') {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$this->search($qb, $query);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Einträge aller Kanäle, auf die ein Benutzer Zugriff hat.
	 *
	 * @param int[] $channelIds
	 * @return LogEntry[]
	 */
	public function findForChannels(array $channelIds, int $limit = 50, int $offset = 0, ?int $postId = null, ?string $status = null, ?string $query = null): array {
		if ($channelIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('channel_id', $qb->createNamedParameter(array_values($channelIds), IQueryBuilder::PARAM_INT_ARRAY)));
		if ($postId !== null) {
			$qb->andWhere($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)));
		}
		if ($status !== null && $status !== '') {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$this->search($qb, $query);
		$qb->orderBy('sent_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $channelIds
	 */
	public function countForChannels(array $channelIds, ?int $postId = null, ?string $status = null, ?string $query = null): int {
		if ($channelIds === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->in('channel_id', $qb->createNamedParameter(array_values($channelIds), IQueryBuilder::PARAM_INT_ARRAY)));
		if ($postId !== null) {
			$qb->andWhere($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)));
		}
		if ($status !== null && $status !== '') {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$this->search($qb, $query);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Fehlgeschlagene und verpasste Sendungen seit einem Zeitpunkt, je Ergebnis gezählt.
	 *
	 * @param int[] $channelIds
	 * @return array{error:int,skipped:int,latest:int}
	 */
	public function problemsSince(array $channelIds, int $since): array {
		$out = ['error' => 0, 'skipped' => 0, 'latest' => 0];
		if ($channelIds === []) {
			return $out;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->func()->max('sent_at'), 'latest')
			->from($this->getTableName())
			->where($qb->expr()->in('channel_id', $qb->createNamedParameter(array_values($channelIds), IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter([LogEntry::STATUS_ERROR, LogEntry::STATUS_SKIPPED], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gt('sent_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$out[(string)$row['status']] = (int)$row['cnt'];
			$out['latest'] = max($out['latest'], (int)$row['latest']);
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @param int[] $channelIds
	 */
	public function deleteForChannels(array $channelIds): int {
		if ($channelIds === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('channel_id', $qb->createNamedParameter(array_values($channelIds), IQueryBuilder::PARAM_INT_ARRAY)));
		return $qb->executeStatement();
	}

	public function deleteForUser(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $qb->executeStatement();
	}

	public function deleteOlderThan(int $timestamp): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('sent_at', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** Volltextsuche in gesendetem Text, Titel und Hinweis: alle Wörter müssen vorkommen. */
	private function search(IQueryBuilder $qb, ?string $query): void {
		if ($query === null || trim($query) === '') {
			return;
		}
		foreach (array_slice(preg_split('/\s+/u', trim($query)) ?: [], 0, 6) as $word) {
			$like = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($word) . '%');
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('content', $like),
				$qb->expr()->iLike('post_title', $like),
				$qb->expr()->iLike('detail', $like),
			));
		}
	}

	/** Letzte erfolgreiche Sendung eines Posts. */
	public function latestOk(int $postId): ?LogEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(LogEntry::STATUS_OK)))
			->orderBy('sent_at', 'DESC')
			->setMaxResults(1);
		$list = $this->findEntities($qb);
		return $list[0] ?? null;
	}

	/**
	 * Erfolgreiche Sendungen eines Kanals im Zeitraum, älteste zuerst.
	 *
	 * @return LogEntry[]
	 */
	public function findSent(int $channelId, int $from, int $to, bool $onlyWithTopics = false): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(LogEntry::STATUS_OK)))
			->andWhere($qb->expr()->gte('sent_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('sent_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		if ($onlyWithTopics) {
			$qb->andWhere($qb->expr()->isNotNull('topics'));
		}
		$qb->orderBy('sent_at', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @throws \OCP\AppFramework\Db\DoesNotExistException */
	public function findById(int $id): LogEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}
}

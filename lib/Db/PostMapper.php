<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Post>
 */
class PostMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tgp_posts', Post::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findForUser(int $id, string $userId): Post {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * @return Post[]
	 */
	public function findAllForUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findById(int $id): Post {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @param int[] $channelIds
	 * @return Post[]
	 */
	public function findByChannels(array $channelIds): array {
		if ($channelIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('channel_id', $qb->createNamedParameter(array_values($channelIds), IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	public function deleteByChannel(int $channelId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * @return Post[]
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('next_run', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Fällige, aktive Posts in Reihenfolge ihres Termins.
	 *
	 * @return Post[]
	 */
	public function findDue(int $now, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->isNotNull('next_run'))
			->andWhere($qb->expr()->lte('next_run', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('next_run', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Aktive Posts, deren Termin schon vor $before lag und die trotzdem noch nicht gesendet sind.
	 */
	public function countOverdue(int $before): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->isNotNull('next_run'))
			->andWhere($qb->expr()->lte('next_run', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function countByChannel(int $channelId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Setzt next_run nur, wenn er noch den erwarteten Wert hat.
	 * Verhindert doppelten Versand bei parallel laufenden Prozessen.
	 */
	public function claim(int $id, int $expectedNextRun, ?int $newNextRun): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('next_run', $qb->createNamedParameter($newNextRun, $newNextRun === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('next_run', $qb->createNamedParameter($expectedNextRun, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}

	/** Stand der Sammlungs-Reihenfolge speichern, ohne andere Felder zu berühren. */
	public function updateRotation(int $id, ?string $rotation): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('rotation', $qb->createNamedParameter($rotation, $rotation === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return Post[] */
	public function findBySeries(int $seriesId): array {
		return $this->findByColumn('series_id', $seriesId);
	}

	/** @return Post[] */
	public function findByEvent(int $eventId): array {
		return $this->findByColumn('event_id', $eventId);
	}

	/** @return Post[] Posts, die nach diesem Post gesendet werden */
	public function findFollowers(int $postId): array {
		return $this->findByColumn('follow_post_id', $postId);
	}

	/** @return Post[] */
	private function findByColumn(string $column, int $value): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** Termin setzen, ohne andere Felder zu berühren (Folgeposts). */
	public function setNextRun(int $id, ?int $nextRun): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('next_run', $qb->createNamedParameter($nextRun, $nextRun === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

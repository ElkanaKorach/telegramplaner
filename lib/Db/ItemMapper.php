<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Item>
 */
class ItemMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tgp_items', Item::class);
	}

	/**
	 * @return Item[] in der Reihenfolge der Liste
	 */
	public function findByCollection(int $collectionId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findInCollection(int $collectionId, int $itemId): Item {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findByRefKey(int $collectionId, string $refKey): ?Item {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('ref_key', $qb->createNamedParameter($refKey)))
			->setMaxResults(1);
		$items = $this->findEntities($qb);
		return $items[0] ?? null;
	}

	/**
	 * Eigener Text zu einer Stelle aus irgendeiner Versliste (z. B. Schlachter 2000).
	 */
	public function findCustomByRefKey(string $refKey): ?Item {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('ref_key', $qb->createNamedParameter($refKey)))
			->andWhere($qb->expr()->eq('custom', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('id', 'ASC')
			->setMaxResults(1);
		$items = $this->findEntities($qb);
		return $items[0] ?? null;
	}

	public function countByCollection(int $collectionId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function maxPosition(int $collectionId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('position'))
			->from($this->getTableName())
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$max = (int)$result->fetchOne();
		$result->closeCursor();
		return $max;
	}

	public function setPosition(int $itemId, int $position): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('position', $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteByCollection(int $collectionId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

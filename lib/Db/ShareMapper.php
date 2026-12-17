<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Share>
 */
class ShareMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tgp_shares', Share::class);
	}

	/**
	 * @return Share[]
	 */
	public function findByChannel(int $channelId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Freigaben, die einen Benutzer direkt oder über seine Gruppen betreffen.
	 *
	 * @param string[] $groupIds
	 * @return Share[]
	 */
	public function findForRecipient(string $userId, array $groupIds): array {
		$qb = $this->db->getQueryBuilder();
		$userMatch = $qb->expr()->andX(
			$qb->expr()->eq('share_type', $qb->createNamedParameter(Share::TYPE_USER)),
			$qb->expr()->eq('share_with', $qb->createNamedParameter($userId)),
		);
		$qb->select('*')->from($this->getTableName());
		if ($groupIds === []) {
			$qb->where($userMatch);
		} else {
			$qb->where($qb->expr()->orX(
				$userMatch,
				$qb->expr()->andX(
					$qb->expr()->eq('share_type', $qb->createNamedParameter(Share::TYPE_GROUP)),
					$qb->expr()->in('share_with', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)),
				),
			));
		}
		return $this->findEntities($qb);
	}

	public function deleteByChannel(int $channelId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteRecipient(string $type, string $with): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($with)))
			->executeStatement();
	}
}

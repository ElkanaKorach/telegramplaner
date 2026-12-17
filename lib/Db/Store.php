<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Schlanker Zugriff auf einfache Tabellen der App als Arrays.
 * Bedingungen: ['spalte' => wert] (gleich), ['spalte' => ['<', wert]], ['spalte' => ['in', [..]]], ['spalte' => null] (IS NULL).
 */
class Store {
	public function __construct(
		protected IDBConnection $db,
	) {
	}

	public function insert(string $table, array $row): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($row as $col => $value) {
			$qb->setValue($col, $this->param($qb, $value));
		}
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	public function update(string $table, array $where, array $values): int {
		if ($values === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update($table);
		foreach ($values as $col => $value) {
			$qb->set($col, $this->param($qb, $value));
		}
		$this->where($qb, $where);
		return $qb->executeStatement();
	}

	public function delete(string $table, array $where): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table);
		$this->where($qb, $where);
		return $qb->executeStatement();
	}

	/**
	 * @return array<array<string,mixed>>
	 */
	public function select(string $table, array $where = [], array $order = [], ?int $limit = null, ?int $offset = null, array $columns = ['*']): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)->from($table);
		$this->where($qb, $where);
		foreach ($order as $col => $dir) {
			$qb->addOrderBy($col, $dir);
		}
		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}
		if ($offset !== null) {
			$qb->setFirstResult($offset);
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	public function one(string $table, array $where, array $order = []): ?array {
		return $this->select($table, $where, $order, 1)[0] ?? null;
	}

	public function count(string $table, array $where = []): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from($table);
		$this->where($qb, $where);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private function where(IQueryBuilder $qb, array $where): void {
		foreach ($where as $col => $cond) {
			if ($cond === null) {
				$qb->andWhere($qb->expr()->isNull($col));
				continue;
			}
			if (is_array($cond)) {
				[$op, $value] = $cond;
				$expr = match ($op) {
					'<' => $qb->expr()->lt($col, $this->param($qb, $value)),
					'<=' => $qb->expr()->lte($col, $this->param($qb, $value)),
					'>' => $qb->expr()->gt($col, $this->param($qb, $value)),
					'>=' => $qb->expr()->gte($col, $this->param($qb, $value)),
					'!=' => $qb->expr()->neq($col, $this->param($qb, $value)),
					'notnull' => $qb->expr()->isNotNull($col),
					'like' => $qb->expr()->iLike($col, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter((string)$value) . '%')),
					'in' => $value === [] ? $qb->expr()->eq($qb->createNamedParameter(1, IQueryBuilder::PARAM_INT), $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
						: $qb->expr()->in($col, $qb->createNamedParameter(array_values($value), is_int(reset($value)) ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY)),
					default => throw new \InvalidArgumentException('Unbekannter Vergleich ' . $op),
				};
				$qb->andWhere($expr);
				continue;
			}
			$qb->andWhere($qb->expr()->eq($col, $this->param($qb, $cond)));
		}
	}

	private function param(IQueryBuilder $qb, mixed $value) {
		return match (true) {
			$value === null => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
			is_bool($value) => $qb->createNamedParameter($value, IQueryBuilder::PARAM_BOOL),
			is_int($value) => $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT),
			default => $qb->createNamedParameter((string)$value),
		};
	}
}

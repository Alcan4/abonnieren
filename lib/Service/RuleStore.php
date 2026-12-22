<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCA\Watchdog\Model\Rule;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class RuleStore {
	private const TABLE = 'watchdog_rules';

	public function __construct(private IDBConnection $db) {
	}

	public function find(string $userId, int $fileId): ?Rule {
		$qb = $this->db->getQueryBuilder();
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $this->load($qb)[0] ?? null;
	}

	/** @return list<Rule> */
	public function forUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->orderBy('id', 'DESC');
		return $this->load($qb);
	}

	/**
	 * @param list<int> $fileIds
	 * @return list<Rule>
	 */
	public function forFiles(array $fileIds, ?string $userId = null): array {
		$rules = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			if ($userId !== null) {
				$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			}
			array_push($rules, ...$this->load($qb));
		}
		return $rules;
	}

	/** Creates or replaces the rule in place. Every save gets a new revision. */
	public function save(Rule $rule): Rule {
		$values = [
			'events' => [$rule->events, IQueryBuilder::PARAM_INT],
			'is_recursive' => [$rule->recursive ? 1 : 0, IQueryBuilder::PARAM_INT],
			'channels' => [$rule->channels, IQueryBuilder::PARAM_INT],
			'options' => [$rule->optionsJson(), IQueryBuilder::PARAM_STR],
			'expires_at' => [$rule->expiresAt, IQueryBuilder::PARAM_INT],
			'snoozed_until' => [$rule->snoozedUntil, IQueryBuilder::PARAM_INT],
			'missing_since' => [0, IQueryBuilder::PARAM_INT],
			'revision' => [bin2hex(random_bytes(8)), IQueryBuilder::PARAM_STR],
		];
		if (!$this->update($rule, $values)) {
			$this->db->insertIgnoreConflict(self::TABLE, [
				'user_id' => $rule->userId,
				'file_id' => $rule->fileId,
				...array_map(static fn (array $value): int|string => $value[0], $values),
			]);
			// Someone else may have created the row in between. Ours is the newer input.
			$this->update($rule, $values);
		}
		return $this->find($rule->userId, $rule->fileId)
			?? throw new \RuntimeException('The rule was removed while it was being saved');
	}

	private function update(Rule $rule, array $values): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$qb->set($column, $qb->createNamedParameter($value, $type));
		}
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($rule->userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($rule->fileId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() > 0;
	}

	public function delete(string $userId, int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/**
	 * Rules in id order, for the clean-up job.
	 *
	 * @return list<array{rule: Rule, missingSince: int}>
	 */
	public function after(int $id, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->gt('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): array => [
			'rule' => Rule::fromRow($row),
			'missingSince' => (int)$row['missing_since'],
		], $rows);
	}

	public function setMissingSince(int $id, int $time): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('missing_since', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @return list<Rule> */
	private function load(IQueryBuilder $qb): array {
		$result = $qb->select('*')->from(self::TABLE)->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(Rule::fromRow(...), $rows);
	}
}

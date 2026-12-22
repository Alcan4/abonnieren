<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Remembers what was reported recently. This lives in the database because many
 * servers have no shared memory cache, where a cache based guard does nothing.
 */
class RepeatGuard {
	private const TABLE = 'watchdog_recent';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	/** True for exactly one caller per period, also when several requests ask at once. */
	public function claim(string $what, int $seconds): bool {
		if ($seconds < 1) {
			return true;
		}
		$now = $this->time->getTime();
		$key = hash('sha256', $what);
		if ($this->db->insertIgnoreConflict(self::TABLE, ['id' => $key, 'until_at' => $now + $seconds]) === 1) {
			return true;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('until_at', $qb->createNamedParameter($now + $seconds, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($key)))
			->andWhere($qb->expr()->lte('until_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}

	public function forgetOld(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->lte('until_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}

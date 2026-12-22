<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Service;

use OCA\Filebell\Model\FileEvent;
use OCA\Filebell\Model\Rule;
use OCP\IDBConnection;
use OCP\IUserManager;

/** Copies the subscriptions of the app Abonnieren, version 1.0 to 1.1.12. Its own data stays untouched. */
class AbonnierenImport {
	private const SOURCE = 'abonnieren_object_rules';

	public function __construct(
		private IDBConnection $db,
		private RuleStore $rules,
		private IUserManager $users,
	) {
	}

	public function isAvailable(): bool {
		return $this->db->tableExists(self::SOURCE);
	}

	/** @return array{imported:int,existing:int,skipped:int} */
	public function run(bool $dryRun, bool $overwrite): array {
		$counts = ['imported' => 0, 'existing' => 0, 'skipped' => 0];
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('*')->from(self::SOURCE)->orderBy('id')->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			$rule = self::convert($row);
			if ($rule->events === 0 || $rule->channels === 0 || !$this->users->userExists($rule->userId)) {
				$counts['skipped']++;
			} elseif (!$overwrite && $this->rules->find($rule->userId, $rule->fileId) !== null) {
				$counts['existing']++;
			} else {
				if (!$dryRun) {
					$this->rules->save($rule);
				}
				$counts['imported']++;
			}
		}
		return $counts;
	}

	/**
	 * Older versions lack most columns. Their fixed behaviour is the default here.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function convert(array $row): Rule {
		$list = static fn (string $key): array => array_values(array_filter(
			array_map(trim(...), explode(',', (string)($row[$key] ?? ''))),
			static fn (string $item): bool => $item !== '',
		));
		$quiet = (string)($row['quiet_start'] ?? '') !== '' && (string)($row['quiet_end'] ?? '') !== '';
		$digest = (string)($row['digest_mode'] ?? '');
		$zone = (string)($row['quiet_timezone'] ?? '');
		return new Rule(
			userId: (string)$row['user_id'],
			fileId: (int)$row['node_id'],
			events: (int)$row['event_mask'] & FileEvent::ALL,
			recursive: in_array($row['recursive'], [true, 1, '1', 't'], true),
			channels: (int)($row['channel_mask'] ?? Rule::EMAIL) & (Rule::EMAIL | Rule::NOTIFICATION),
			repeatAfter: (int)($row['debounce_seconds'] ?? 600),
			skipExtensions: $list('excluded_extensions'),
			skipFolders: $list('excluded_folders'),
			quietFrom: $quiet ? (string)$row['quiet_start'] : '',
			quietTo: $quiet ? (string)$row['quiet_end'] : '',
			digest: in_array($digest, ['hourly', 'daily'], true) ? $digest : 'off',
			digestAt: (string)($row['digest_time'] ?? '') ?: '08:00',
			// UTC is what the old app stored when nobody had chosen a time zone.
			timezone: $zone === 'UTC' ? '' : $zone,
			expiresAt: (int)($row['expires_at'] ?? 0),
			snoozedUntil: (int)($row['snoozed_until'] ?? 0),
		);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCA\Watchdog\Mail\MailComposer;
use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Recipient;
use OCA\Watchdog\Model\Rule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Holds what is still to be mailed, as facts and not as finished messages. The
 * text is written at sending time, in the language and time zone of the reader,
 * after checking that this person may still see the file and still wants to know.
 *
 * Rows disappear as soon as they are dealt with. A worker reserves rows before
 * sending. If it dies between handing over a message and removing the rows, that
 * message goes out a second time: SMTP offers no way around that.
 */
class MailQueue {
	public const MAX_ATTEMPTS = 6;
	public const MAX_ITEMS = 50;
	private const TABLE = 'watchdog_queue';
	private const LEASE = 1800;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
		private IDateTimeZone $zones,
		private IURLGenerator $urls,
		private IUserManager $users,
		private IMailer $mailer,
		private RuleStore $rules,
		private RecipientFinder $finder,
		private UserFiles $files,
		private MailComposer $composer,
		private LoggerInterface $logger,
	) {
	}

	public function add(Recipient $recipient, Node $node, FileEvent $event, ?string $actorId, bool $viaLink): void {
		$rule = $recipient->rule;
		$now = $this->time->getTime();
		[$sendAt, $group] = Schedule::plan($rule, $now, $this->zone($rule));
		$parentId = (int)$node->getParent()->getId();
		if ($group === 'burst') {
			$group .= ':' . hash('sha256', implode("\0", [$event->key(), $actorId ?? '', (string)$parentId]));
		}
		$this->db->insertIgnoreConflict(self::TABLE, [
			'user_id' => $rule->userId,
			'rule_id' => $rule->id,
			'rule_revision' => $rule->revision,
			'event' => $event->value,
			'file_id' => (int)$node->getId(),
			'parent_id' => $parentId,
			'is_folder' => $node instanceof Folder ? 1 : 0,
			'path' => $recipient->path,
			'actor_id' => $actorId ?? '',
			'via_link' => $viaLink ? 1 : 0,
			'link' => $event === FileEvent::Delete ? '' : $this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $node->getId()]),
			'group_key' => $group,
			'created_at' => $now,
			'send_at' => $sendAt,
			'attempts' => 0,
			'lease' => '',
			'lease_until' => 0,
		]);
	}

	/** Sends everything that is due and returns the number of emails. */
	public function send(int $maxSeconds = 240): int {
		$started = $this->time->getTime();
		$this->releaseAbandoned($started);
		$sent = 0;
		foreach ($this->dueGroups($started) as [$userId, $group]) {
			while (($rows = $this->reserve($userId, $group)) !== []) {
				$sent += $this->process($userId, $rows) ? 1 : 0;
				if ($this->time->getTime() - $started >= $maxSeconds) {
					return $sent;
				}
			}
		}
		return $sent;
	}

	public function deleteForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return list<array{0:string,1:string}> */
	private function dueGroups(int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id', 'group_key')
			->selectAlias($qb->func()->min('created_at'), 'first_at')
			->selectAlias($qb->func()->max('send_at'), 'last_at')
			->from(self::TABLE)
			->where($qb->expr()->eq('lease', $qb->createNamedParameter('')))
			->groupBy('user_id', 'group_key')
			->having($qb->expr()->lte($qb->func()->min('send_at'), $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$groups = [];
		while (($row = $result->fetch()) !== false) {
			$stillGoing = str_starts_with((string)$row['group_key'], 'burst')
				&& (int)$row['last_at'] > $now
				&& (int)$row['first_at'] > $now - Schedule::BURST_LIMIT;
			if (!$stillGoing) {
				$groups[] = [(string)$row['user_id'], (string)$row['group_key']];
			}
		}
		$result->closeCursor();
		return $groups;
	}

	/** @return list<array<string,mixed>> rows that belong to this worker alone */
	private function reserve(string $userId, string $group): array {
		$now = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('group_key', $qb->createNamedParameter($group)))
			->andWhere($qb->expr()->eq('lease', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->lte('send_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(self::MAX_ITEMS);
		$result = $qb->executeQuery();
		$ids = array_map(intval(...), $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		if ($ids === []) {
			return [];
		}

		$lease = bin2hex(random_bytes(16));
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('lease', $qb->createNamedParameter($lease))
			->set('lease_until', $qb->createNamedParameter($now + self::LEASE, IQueryBuilder::PARAM_INT))
			->set('attempts', $qb->func()->add('attempts', $qb->expr()->literal(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('lease', $qb->createNamedParameter('')))
			->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('lease', $qb->createNamedParameter($lease)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	/** @param non-empty-list<array<string,mixed>> $rows */
	private function process(string $userId, array $rows): bool {
		$now = $this->time->getTime();
		$ready = [];
		$drop = [];
		foreach ($rows as $row) {
			try {
				$recipient = $this->recheck($row);
			} catch (\Throwable $e) {
				$this->retry([$row], $e);
				continue;
			}
			if ($recipient === null) {
				$drop[] = $row;
				continue;
			}
			$allowedAt = Schedule::afterQuietHours($now, $recipient->rule, $this->zone($recipient->rule));
			if ($allowedAt > $now) {
				// Quiet hours began while the message was waiting, or after a failed attempt.
				$this->postpone([$row], $allowedAt, false, 'held');
				continue;
			}
			$ready[] = ['path' => $recipient->path] + $row;
		}

		$user = $this->users->get($userId);
		$address = $user?->getEMailAddress();
		if ($user === null || $address === null || $address === '') {
			array_push($drop, ...$ready);
			$ready = [];
		}
		$this->remove($drop);
		if ($ready === []) {
			return false;
		}

		try {
			$message = $this->mailer->createMessage();
			$message->setTo([$address => $user->getDisplayName()]);
			$message->useTemplate($this->composer->compose($user, $ready));
			if ($this->mailer->send($message) !== []) {
				throw new \RuntimeException('The mail server refused the recipient');
			}
		} catch (\Throwable $e) {
			$this->retry($ready, $e);
			return false;
		}
		$this->remove($ready);
		return true;
	}

	/** Would this person still be told about it today? */
	private function recheck(array $row): ?Recipient {
		$userId = (string)$row['user_id'];
		$event = FileEvent::from((int)$row['event']);
		if ($event !== FileEvent::Delete) {
			$node = $this->files->find($userId, (int)$row['file_id']);
			if ($node === null) {
				return null;
			}
			$found = $this->finder->find($node, $event, (string)$row['actor_id'] === '' ? null : (string)$row['actor_id'], $userId)[0] ?? null;
			return $found?->rule->wantsEmail() === true ? $found : null;
		}

		// The item is gone, so its rule must be exactly the one that applied then.
		$now = $this->time->getTime();
		foreach ($this->rules->forUser($userId) as $rule) {
			if ($rule->id !== (int)$row['rule_id']) {
				continue;
			}
			$allowed = $rule->revision === (string)$row['rule_revision'] && !$rule->isExpired($now)
				&& ($rule->fileId === (int)$row['file_id'] || $this->files->find($userId, (int)$row['parent_id']) !== null);
			return $allowed ? new Recipient($rule, (string)$row['path']) : null;
		}
		return null;
	}

	/** @param list<array<string,mixed>> $rows */
	private function retry(array $rows, \Throwable $e): void {
		$attempts = (int)$rows[0]['attempts'];
		$this->logger->log($attempts >= self::MAX_ATTEMPTS ? 'error' : 'warning', 'An email could not be sent', [
			'app' => 'watchdog', 'subscriber' => $rows[0]['user_id'], 'attempt' => $attempts, 'exception' => $e,
		]);
		$final = array_values(array_filter($rows, static fn (array $row): bool => (int)$row['attempts'] >= self::MAX_ATTEMPTS));
		$again = array_values(array_filter($rows, static fn (array $row): bool => (int)$row['attempts'] < self::MAX_ATTEMPTS));
		$this->remove($final);
		if ($again !== []) {
			// 5, 10, 20, 40 and 80 minutes: enough to survive a restart of the mail server.
			$this->postpone($again, $this->time->getTime() + 300 * 2 ** ((int)$again[0]['attempts'] - 1), true);
		}
	}

	/** @param non-empty-list<array<string,mixed>> $rows */
	private function postpone(array $rows, int $until, bool $countAttempt, ?string $group = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('lease', $qb->createNamedParameter(''))
			->set('lease_until', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('send_at', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT));
		if (!$countAttempt) {
			$qb->set('attempts', $qb->createNamedParameter((int)$rows[0]['attempts'] - 1, IQueryBuilder::PARAM_INT));
		}
		if ($group !== null) {
			$qb->set('group_key', $qb->createNamedParameter($group));
		}
		$this->whereOurs($qb, $rows)->executeStatement();
	}

	/** @param list<array<string,mixed>> $rows */
	private function remove(array $rows): void {
		if ($rows === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$this->whereOurs($qb->delete(self::TABLE), $rows)->executeStatement();
	}

	/** @param non-empty-list<array<string,mixed>> $rows */
	private function whereOurs(IQueryBuilder $qb, array $rows): IQueryBuilder {
		$ids = array_map(static fn (array $row): int => (int)$row['id'], $rows);
		return $qb->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('lease', $qb->createNamedParameter((string)$rows[0]['lease'])));
	}

	/** Frees rows of a worker that died, and gives up on rows that keep killing workers. */
	private function releaseAbandoned(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('lease', $qb->createNamedParameter(''))
			->where($qb->expr()->neq('lease', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->lte('lease_until', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('lease', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->gte('attempts', $qb->createNamedParameter(self::MAX_ATTEMPTS, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function zone(Rule $rule): \DateTimeZone {
		return $rule->timezone !== ''
			? new \DateTimeZone($rule->timezone)
			: $this->zones->getTimeZone(false, $rule->userId);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Service;

use OCA\Filebell\Model\FileEvent;
use OCA\Filebell\Model\Recipient;
use OCA\Filebell\Model\Rule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Decides who hears about an event.
 *
 * For each person only the closest rule counts: a rule on the item itself, then
 * one on its folder, then recursive ones further up. That rule decides alone,
 * so switching an event off on a subfolder really switches it off there.
 */
class RecipientFinder {
	public function __construct(
		private RuleStore $rules,
		private UserFiles $files,
		private IUserManager $users,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<Recipient> */
	public function find(Node $node, FileEvent $event, ?string $actorId, ?string $onlyUserId = null): array {
		$lineage = $this->lineage($node);
		if ($lineage === []) {
			return [];
		}
		$distances = array_flip(array_map(strval(...), array_column($lineage, 'id')));
		$now = $this->time->getTime();

		/** @var array<string,array{0:int,1:Rule}> $closest */
		$closest = [];
		foreach ($this->rules->forFiles(array_column($lineage, 'id'), $onlyUserId) as $rule) {
			$distance = $distances[(string)$rule->fileId];
			if ($rule->userId === $actorId || $rule->isExpired($now) || ($distance > 1 && !$rule->recursive)) {
				continue;
			}
			if (!isset($closest[$rule->userId]) || $distance < $closest[$rule->userId][0]) {
				$closest[$rule->userId] = [$distance, $rule];
			}
		}

		$recipients = [];
		foreach ($closest as [$distance, $rule]) {
			if (!$rule->covers($event) || $rule->isSnoozed($now)) {
				continue;
			}
			$isFile = $node instanceof File;
			if ($isFile && $rule->skipsFileName($node->getName())) {
				continue;
			}
			$folders = array_reverse(array_column(array_slice($lineage, $isFile ? 1 : 0, max(0, $distance - ($isFile ? 1 : 0))), 'name'));
			if ($rule->skipsFolder($folders)) {
				continue;
			}
			$path = $this->visiblePath($rule->userId, $node);
			if ($path !== null) {
				$recipients[] = new Recipient($rule, $path);
			}
		}
		return $recipients;
	}

	private function visiblePath(string $userId, Node $node): ?string {
		try {
			if ($this->users->get($userId)?->isEnabled() !== true) {
				return null;
			}
			$visible = $this->files->find($userId, (int)$node->getId());
			return $visible === null ? null : UserFiles::path($visible);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not check the file access of a subscriber', [
				'app' => 'filebell', 'fileId' => $node->getId(), 'subscriber' => $userId, 'exception' => $e,
			]);
			return null;
		}
	}

	/**
	 * The item and its parent folders, closest first.
	 *
	 * Someone working in a shared folder sees only the shared part of the tree.
	 * The owner's view has all of it, including folders above the share.
	 *
	 * @return list<array{id:int,name:string}>
	 */
	private function lineage(Node $node): array {
		$current = $node;
		try {
			$ownerId = $node->getOwner()?->getUID();
			if ($ownerId !== null && $ownerId !== '') {
				$current = $this->files->find($ownerId, (int)$node->getId()) ?? $node;
			}
		} catch (\Throwable) {
			// Some storages have no owner. The view of the acting person is all there is.
		}

		$lineage = [];
		while (UserFiles::path($current) !== null && count($lineage) < 200) {
			$lineage[] = ['id' => (int)$current->getId(), 'name' => $current->getName()];
			if (UserFiles::path($current) === '/') {
				break;
			}
			$current = $current->getParent();
		}
		return $lineage;
	}
}

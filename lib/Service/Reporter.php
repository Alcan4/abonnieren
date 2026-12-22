<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCA\Watchdog\Activity\ActivityWriter;
use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Recipient;
use OCA\Watchdog\Notification\NotificationWriter;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/** Passes one event on to everybody who asked for it. One failing channel or person never affects another. */
class Reporter {
	/** @var array<string,true> events already handled in this request */
	private array $handled = [];

	public function __construct(
		private RecipientFinder $finder,
		private RequestInfo $request,
		private RepeatGuard $guard,
		private MailQueue $queue,
		private NotificationWriter $notifications,
		private ActivityWriter $activities,
		private LoggerInterface $logger,
	) {
	}

	/** @param list<Recipient>|null $recipients known in advance for deleted items */
	public function report(Node $node, FileEvent $event, ?array $recipients = null): void {
		$fileId = (int)$node->getId();
		if ($fileId < 1 || isset($this->handled[$event->key() . $fileId])) {
			return;
		}
		$this->handled[$event->key() . $fileId] = true;
		if ($event === FileEvent::Upload) {
			// Nextcloud announces a new file twice: as created and as written.
			$this->handled[FileEvent::Change->key() . $fileId] = true;
		}

		$actorId = $this->request->actorId($node);
		$link = $actorId === null ? $this->request->publicLink() : null;
		foreach ($recipients ?? $this->finder->find($node, $event, $actorId) as $recipient) {
			try {
				$this->tell($recipient, $node, $event, $actorId, $link);
			} catch (\Throwable $e) {
				$this->logFailure($recipient, $fileId, $e);
			}
		}
	}

	private function tell(Recipient $recipient, Node $node, FileEvent $event, ?string $actorId, ?string $link): void {
		$rule = $recipient->rule;
		$scope = implode("\0", ['', $rule->userId, (string)$node->getId(), $actorId ?? '', $link ?? '']);
		if (!$this->guard->claim($event->key() . $scope, $rule->repeatAfter)) {
			return;
		}
		if ($event === FileEvent::Upload) {
			// Saving a file right after creating it is no news either.
			$this->guard->claim(FileEvent::Change->key() . $scope, $rule->repeatAfter);
		}

		$channels = [
			$rule->wantsNotification() ? fn () => $this->notifications->write($recipient, $node, $event, $actorId, $link !== null) : null,
			$rule->wantsEmail() ? fn () => $this->queue->add($recipient, $node, $event, $actorId, $link !== null) : null,
			fn () => $this->activities->write($recipient, $node, $event, $actorId, $link !== null),
		];
		foreach (array_filter($channels) as $send) {
			try {
				$send();
			} catch (\Throwable $e) {
				$this->logFailure($recipient, (int)$node->getId(), $e);
			}
		}
	}

	private function logFailure(Recipient $recipient, int $fileId, \Throwable $e): void {
		$this->logger->error('Could not report a file event', [
			'app' => 'watchdog', 'fileId' => $fileId, 'subscriber' => $recipient->rule->userId, 'exception' => $e,
		]);
	}
}

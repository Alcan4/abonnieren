<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Listener;

use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Recipient;
use OCA\Watchdog\Service\RecipientFinder;
use OCA\Watchdog\Service\Reporter;
use OCA\Watchdog\Service\RequestInfo;
use OCA\Watchdog\Service\UserFiles;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Folder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/**
 * Turns Nextcloud's file events into ours. Nothing in here may ever break the
 * file operation that is going on, so every error ends in the log.
 *
 * @template-implements IEventListener<Event>
 */
class FileListener implements IEventListener {
	/** @var array<string,list<Recipient>> who could see an item right before its deletion */
	private array $beforeDeletion = [];
	/** @var list<string> folders that this request downloads as one archive */
	private array $archived = [];

	public function __construct(
		private Reporter $reporter,
		private RecipientFinder $finder,
		private RequestInfo $request,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			match (true) {
				$event instanceof NodeCreatedEvent => $this->report($event->getNode(), FileEvent::Upload),
				$event instanceof NodeWrittenEvent => $this->written($event->getNode()),
				$event instanceof BeforeNodeDeletedEvent => $this->beforeDeletion($event->getNode()),
				$event instanceof NodeDeletedEvent => $this->deleted($event->getNode()),
				$event instanceof BeforeNodeReadEvent => $this->read($event->getNode()),
				$event instanceof BeforeZipCreatedEvent => $this->archive($event),
				default => null,
			};
		} catch (\Throwable $e) {
			$this->logger->error('Could not process a file event', ['app' => 'watchdog', 'exception' => $e]);
		}
	}

	private function report(Node $node, FileEvent $event): void {
		if ($this->isRelevant($node)) {
			$this->reporter->report($node, $event);
		}
	}

	private function written(Node $node): void {
		if (!$node instanceof Folder) {
			$this->report($node, FileEvent::Change);
		}
	}

	/** Afterwards nobody has access any more, so find the recipients while they do. */
	private function beforeDeletion(Node $node): void {
		if ($this->isRelevant($node)) {
			$this->beforeDeletion[$node->getPath()] = $this->finder->find($node, FileEvent::Delete, $this->request->actorId($node));
		}
	}

	private function deleted(Node $node): void {
		$recipients = $this->beforeDeletion[$node->getPath()] ?? [];
		unset($this->beforeDeletion[$node->getPath()]);
		if ($recipients !== []) {
			$this->reporter->report($node, FileEvent::Delete, $recipients);
		}
	}

	private function read(Node $node): void {
		if ($node instanceof Folder || !$this->request->isDownload()) {
			return;
		}
		foreach ($this->archived as $folder) {
			if (str_starts_with($node->getPath(), $folder)) {
				return;
			}
		}
		$this->report($node, FileEvent::Download);
	}

	private function archive(BeforeZipCreatedEvent $event): void {
		$folder = $event->getFolder();
		if ($folder === null || $event->getFiles() !== []) {
			return; // Selected files are reported one by one when they are read.
		}
		$this->archived[] = rtrim($folder->getPath(), '/') . '/';
		$this->report($folder, FileEvent::Download);
	}

	/** Leaves out versions, the trash bin, app data, partial uploads and lock files. */
	private function isRelevant(Node $node): bool {
		return UserFiles::path($node) !== null
			&& preg_match('/\.part$|\.ocTransferId\d+|^\.~lock\..*#$|^~\$/', $node->getName()) !== 1;
	}
}

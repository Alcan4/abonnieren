<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Notification;

use OCA\Filebell\AppInfo\Application;
use OCA\Filebell\Model\FileEvent;
use OCA\Filebell\Model\Recipient;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Notification\IManager;

class NotificationWriter {
	public function __construct(private IManager $manager) {
	}

	public function write(Recipient $recipient, Node $node, FileEvent $event, ?string $actorId, bool $viaLink): void {
		$notification = $this->manager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($recipient->rule->userId)
			->setDateTime(new \DateTime())
			->setObject('file', (string)$node->getId())
			->setSubject($event->key(), [
				'path' => $recipient->path,
				'folder' => $node instanceof Folder,
				'actor' => $actorId ?? '',
				'link' => $viaLink,
			]);
		$this->manager->notify($notification);
	}
}

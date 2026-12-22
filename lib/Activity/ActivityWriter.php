<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Activity;

use OCA\Watchdog\AppInfo\Application;
use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Recipient;
use OCP\Activity\IManager;
use OCP\Files\Node;

class ActivityWriter {
	public function __construct(private IManager $manager) {
	}

	public function write(Recipient $recipient, Node $node, FileEvent $event, ?string $actorId, bool $viaLink): void {
		$activity = $this->manager->generateEvent();
		$activity->setApp(Application::APP_ID)
			->setType(Setting::ID)
			->setAuthor($actorId ?? '')
			->setAffectedUser($recipient->rule->userId)
			->setSubject($event->key(), ['actor' => $actorId ?? '', 'link' => $viaLink, 'path' => $recipient->path])
			->setObject('files', (int)$node->getId(), $recipient->path);
		$this->manager->publish($activity);
	}
}

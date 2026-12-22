<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Listener;

use OCA\Watchdog\Service\MailQueue;
use OCA\Watchdog\Service\RuleStore;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private RuleStore $rules,
		private MailQueue $queue,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->rules->deleteForUser($event->getUser()->getUID());
			$this->queue->deleteForUser($event->getUser()->getUID());
		}
	}
}

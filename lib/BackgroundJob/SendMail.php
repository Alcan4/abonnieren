<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\BackgroundJob;

use OCA\Watchdog\Service\MailQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Runs with every cron call. */
class SendMail extends TimedJob {
	public function __construct(ITimeFactory $time, private MailQueue $queue) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void {
		$this->queue->send();
	}
}

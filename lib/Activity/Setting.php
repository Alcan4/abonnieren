<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Activity;

use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/** Watchdog sends its own emails, so the activity app offers only its stream for this. */
class Setting extends ActivitySettings {
	public const ID = 'watchdog';

	public function __construct(private IL10N $l) {
	}

	public function getIdentifier(): string {
		return self::ID;
	}

	public function getName(): string {
		return $this->l->t('Something happened to a <strong>file or folder you subscribed to</strong>');
	}

	public function getGroupIdentifier(): string {
		return 'files';
	}

	public function getGroupName(): string {
		return $this->l->t('Files');
	}

	public function getPriority(): int {
		return 60;
	}

	public function canChangeMail(): bool {
		return false;
	}

	public function canChangeNotification(): bool {
		return false;
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}

	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}

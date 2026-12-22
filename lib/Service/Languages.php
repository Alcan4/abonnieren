<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Service;

use OCA\Filebell\AppInfo\Application;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;

class Languages {
	public function __construct(private IFactory $factory) {
	}

	public function forUser(IUser $user): IL10N {
		return $this->get($this->factory->getUserLanguage($user));
	}

	/** Regional variants such as de_AT fall back to the main language, everything else to English. */
	public function get(string $code): IL10N {
		foreach ([$code, preg_split('/[_-]/', $code)[0]] as $candidate) {
			if ($this->factory->languageExists(Application::APP_ID, $candidate)) {
				return $this->factory->get(Application::APP_ID, $candidate);
			}
		}
		return $this->factory->get(Application::APP_ID, 'en');
	}
}

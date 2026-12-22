<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Listener;

use OCA\Watchdog\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/** Adds the sidebar tab when the Files app loads. @template-implements IEventListener<Event> */
class FilesPageListener implements IEventListener {
	public function handle(Event $event): void {
		Util::addInitScript(Application::APP_ID, 'watchdog-files');
		Util::addStyle(Application::APP_ID, 'watchdog');
	}
}

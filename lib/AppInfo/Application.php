<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\AppInfo;

use OCA\Filebell\Listener\FileListener;
use OCA\Filebell\Listener\FilesPageListener;
use OCA\Filebell\Listener\UserDeletedListener;
use OCA\Filebell\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'filebell';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		foreach ([
			NodeCreatedEvent::class,
			NodeWrittenEvent::class,
			BeforeNodeDeletedEvent::class,
			NodeDeletedEvent::class,
			BeforeNodeReadEvent::class,
			BeforeZipCreatedEvent::class,
		] as $event) {
			$context->registerEventListener($event, FileListener::class);
		}
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		// By name: the Files app may not be loadable yet at this point.
		$context->registerEventListener('OCA\Files\Event\LoadAdditionalScriptsEvent', FilesPageListener::class);
		$context->registerNotifierService(Notifier::class);
	}

	public function boot(IBootContext $context): void {
	}
}

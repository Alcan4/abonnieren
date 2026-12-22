<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Notification;

use OCA\Filebell\AppInfo\Application;
use OCA\Filebell\Service\Languages;
use OCA\Filebell\Service\Phrases;
use OCA\Filebell\Service\UserFiles;
use OCP\IURLGenerator;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private Languages $languages,
		private Phrases $phrases,
		private UserFiles $files,
		private IURLGenerator $urls,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Filebell';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getObjectType() !== 'file') {
			throw new UnknownNotificationException();
		}
		$fileId = (int)$notification->getObjectId();
		$params = $notification->getSubjectParameters();
		$path = (string)($params['path'] ?? '');
		if ($notification->getSubject() !== 'delete') {
			// The name comes from the file as it is now. Without access there is nothing to show.
			$node = $this->files->find($notification->getUser(), $fileId);
			$path = $node === null ? null : UserFiles::path($node);
			if ($path === null) {
				throw new AlreadyProcessedException();
			}
			$notification->setLink($this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $fileId]));
		}

		$text = $this->phrases->sentence($this->languages->get($languageCode), $notification->getSubject(),
			(string)($params['actor'] ?? ''), (bool)($params['link'] ?? false));
		if ($text === null) {
			throw new UnknownNotificationException();
		}
		$objects = $this->phrases->objects($fileId, $path, (string)($params['actor'] ?? ''));
		return $notification
			->setRichSubject($text, array_filter($objects, static fn (string $key): bool => str_contains($text, '{' . $key . '}'), ARRAY_FILTER_USE_KEY))
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}

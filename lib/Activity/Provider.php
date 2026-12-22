<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Activity;

use OCA\Filebell\AppInfo\Application;
use OCA\Filebell\Service\Languages;
use OCA\Filebell\Service\Phrases;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;

class Provider implements IProvider {
	public function __construct(
		private Languages $languages,
		private Phrases $phrases,
		private IURLGenerator $urls,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		$params = $event->getSubjectParameters();
		$actorId = (string)($params['actor'] ?? '');
		$text = $event->getApp() === Application::APP_ID
			? $this->phrases->sentence($this->languages->get((string)$language), $event->getSubject(), $actorId, (bool)($params['link'] ?? false))
			: null;
		if ($text === null) {
			throw new UnknownActivityException();
		}
		return $event
			->setRichSubject($text, $this->phrases->objects($event->getObjectId(), (string)($params['path'] ?? $event->getObjectName()), $actorId))
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}

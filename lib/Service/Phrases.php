<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Service;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/** The one-line sentences that notifications and the activity stream share. */
class Phrases {
	public function __construct(
		private IUserManager $users,
		private IURLGenerator $urls,
	) {
	}

	public function sentence(IL10N $l, string $event, string $actorId, bool $viaLink): ?string {
		if ($actorId !== '') {
			return match ($event) {
				'upload' => $l->t('{user} added {file}'),
				'change' => $l->t('{user} changed {file}'),
				'delete' => $l->t('{user} deleted {file}'),
				'download' => $l->t('{user} downloaded {file}'),
				default => null,
			};
		}
		if ($viaLink) {
			return match ($event) {
				'upload' => $l->t('{file} was added through a public link'),
				'change' => $l->t('{file} was changed through a public link'),
				'delete' => $l->t('{file} was deleted through a public link'),
				'download' => $l->t('{file} was downloaded through a public link'),
				default => null,
			};
		}
		return match ($event) {
			'upload' => $l->t('{file} was added'),
			'change' => $l->t('{file} was changed'),
			'delete' => $l->t('{file} was deleted'),
			'download' => $l->t('{file} was downloaded'),
			default => null,
		};
	}

	/** @return array<string,array<string,string>> */
	public function objects(int $fileId, string $path, string $actorId): array {
		$objects = [
			'file' => [
				'type' => 'file',
				'id' => (string)$fileId,
				'name' => basename($path) ?: '/',
				'path' => ltrim($path, '/'),
				'link' => $this->urls->linkToRouteAbsolute('files.View.showFile', ['fileid' => $fileId]),
			],
		];
		if ($actorId !== '') {
			$objects['user'] = [
				'type' => 'user',
				'id' => $actorId,
				'name' => $this->users->getDisplayName($actorId) ?? $actorId,
			];
		}
		return $objects;
	}
}

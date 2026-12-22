<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Model;

/** One person's subscription to one file or folder. */
final class Rule {
	public const EMAIL = 1;
	public const NOTIFICATION = 2;

	/**
	 * @param list<string> $skipExtensions lower case, without the leading dot
	 * @param list<string> $skipFolders paths relative to the subscribed folder
	 * @param string $timezone empty means: use the time zone of the account
	 */
	public function __construct(
		public readonly string $userId,
		public readonly int $fileId,
		public readonly int $events = 0,
		public readonly bool $recursive = true,
		public readonly int $channels = self::EMAIL,
		public readonly int $repeatAfter = 600,
		public readonly array $skipExtensions = [],
		public readonly array $skipFolders = [],
		public readonly string $quietFrom = '',
		public readonly string $quietTo = '',
		public readonly string $digest = 'off',
		public readonly string $digestAt = '08:00',
		public readonly string $timezone = '',
		public readonly int $expiresAt = 0,
		public readonly int $snoozedUntil = 0,
		public readonly int $id = 0,
		public readonly string $revision = '',
	) {
	}

	/** @param array<string,mixed> $row */
	public static function fromRow(array $row): self {
		$o = json_decode((string)$row['options'], true);
		$o = is_array($o) ? $o : [];
		return new self(
			userId: (string)$row['user_id'],
			fileId: (int)$row['file_id'],
			events: (int)$row['events'],
			recursive: (int)$row['is_recursive'] === 1,
			channels: (int)$row['channels'],
			repeatAfter: (int)($o['repeatAfter'] ?? 600),
			skipExtensions: array_values(array_map('strval', $o['skipExtensions'] ?? [])),
			skipFolders: array_values(array_map('strval', $o['skipFolders'] ?? [])),
			quietFrom: (string)($o['quietFrom'] ?? ''),
			quietTo: (string)($o['quietTo'] ?? ''),
			digest: (string)($o['digest'] ?? 'off'),
			digestAt: (string)($o['digestAt'] ?? '08:00'),
			timezone: (string)($o['timezone'] ?? ''),
			expiresAt: (int)$row['expires_at'],
			snoozedUntil: (int)$row['snoozed_until'],
			id: (int)$row['id'],
			revision: (string)$row['revision'],
		);
	}

	public function optionsJson(): string {
		return json_encode([
			'repeatAfter' => $this->repeatAfter,
			'skipExtensions' => $this->skipExtensions,
			'skipFolders' => $this->skipFolders,
			'quietFrom' => $this->quietFrom,
			'quietTo' => $this->quietTo,
			'digest' => $this->digest,
			'digestAt' => $this->digestAt,
			'timezone' => $this->timezone,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
	}

	/** File ids are strings: they may outgrow what JavaScript numbers can hold. */
	public function toApi(): array {
		return [
			'fileId' => (string)$this->fileId,
			'events' => FileEvent::keysFromMask($this->events),
			'recursive' => $this->recursive,
			'email' => $this->wantsEmail(),
			'notification' => $this->wantsNotification(),
			'repeatAfter' => $this->repeatAfter,
			'skipExtensions' => $this->skipExtensions,
			'skipFolders' => $this->skipFolders,
			'quietFrom' => $this->quietFrom,
			'quietTo' => $this->quietTo,
			'digest' => $this->digest,
			'digestAt' => $this->digestAt,
			'timezone' => $this->timezone,
			'expiresAt' => $this->expiresAt,
			'snoozedUntil' => $this->snoozedUntil,
		];
	}

	public function wantsEmail(): bool {
		return ($this->channels & self::EMAIL) !== 0;
	}

	public function wantsNotification(): bool {
		return ($this->channels & self::NOTIFICATION) !== 0;
	}

	public function covers(FileEvent $event): bool {
		return ($this->events & $event->value) !== 0;
	}

	public function isExpired(int $now): bool {
		return $this->expiresAt > 0 && $this->expiresAt <= $now;
	}

	public function isSnoozed(int $now): bool {
		return $this->snoozedUntil > $now;
	}

	/** @param list<string> $folders folder names from the subscribed folder down to the item */
	public function skipsFolder(array $folders): bool {
		$path = implode('/', $folders) . '/';
		foreach ($this->skipFolders as $skipped) {
			if (str_starts_with($path, $skipped . '/')) {
				return true;
			}
		}
		return false;
	}

	public function skipsFileName(string $name): bool {
		$name = mb_strtolower($name);
		foreach ($this->skipExtensions as $extension) {
			if (str_ends_with($name, '.' . $extension)) {
				return true;
			}
		}
		return false;
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Model;

/** What happened to a file. Backed by bits so that a rule stores its events in one integer. */
enum FileEvent: int {
	case Upload = 1;
	case Change = 2;
	case Delete = 4;
	case Download = 8;

	public const ALL = 15;

	public function key(): string {
		return strtolower($this->name);
	}

	/** @return list<string> */
	public static function keysFromMask(int $mask): array {
		return array_values(array_map(
			static fn (self $event): string => $event->key(),
			array_filter(self::cases(), static fn (self $event): bool => ($mask & $event->value) !== 0),
		));
	}

	/** @param array<mixed> $keys */
	public static function maskFromKeys(array $keys): int {
		$mask = 0;
		foreach ($keys as $key) {
			$match = array_filter(self::cases(), static fn (self $event): bool => $event->key() === $key);
			if ($match === []) {
				throw new \InvalidArgumentException('Unknown event');
			}
			$mask |= reset($match)->value;
		}
		return $mask;
	}
}

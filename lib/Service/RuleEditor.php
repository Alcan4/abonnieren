<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Rule;

/**
 * Applies user input to a rule. Settings that are missing from the input keep
 * their current value, so a caller that knows only some of them loses nothing.
 */
final class RuleEditor {
	private const MAX_LIST = 30;
	private const DAY = 86400;

	/** @param array<string,mixed> $input */
	public static function apply(Rule $rule, array $input, bool $isFolder, int $now): Rule {
		$get = static fn (string $key, mixed $current): mixed => array_key_exists($key, $input) ? $input[$key] : $current;

		$events = array_key_exists('events', $input)
			? FileEvent::maskFromKeys(self::list($input['events']))
			: $rule->events;
		if (!$isFolder) {
			$events &= ~FileEvent::Upload->value;
		}
		if ($events === 0) {
			throw new \InvalidArgumentException('Select at least one event');
		}

		$channels = (self::bool($get('email', $rule->wantsEmail())) ? Rule::EMAIL : 0)
			| (self::bool($get('notification', $rule->wantsNotification())) ? Rule::NOTIFICATION : 0);
		if ($channels === 0) {
			throw new \InvalidArgumentException('Select at least one delivery method');
		}

		$repeatAfter = self::int($get('repeatAfter', $rule->repeatAfter));
		if ($repeatAfter < 0 || $repeatAfter > self::DAY) {
			throw new \InvalidArgumentException('The repeat interval must be between 0 seconds and 24 hours');
		}

		$quietFrom = self::clock($get('quietFrom', $rule->quietFrom), true);
		$quietTo = self::clock($get('quietTo', $rule->quietTo), true);
		if (($quietFrom === '') !== ($quietTo === '') || ($quietFrom !== '' && $quietFrom === $quietTo)) {
			throw new \InvalidArgumentException('Quiet hours need two different times');
		}

		$digest = $get('digest', $rule->digest);
		if (!in_array($digest, ['off', 'hourly', 'daily'], true)) {
			throw new \InvalidArgumentException('Unknown summary frequency');
		}

		$timezone = $get('timezone', $rule->timezone);
		if (!is_string($timezone) || ($timezone !== '' && !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))) {
			throw new \InvalidArgumentException('Unknown time zone');
		}

		// An unchanged date in the past is fine: it is how an expired rule is stored.
		$expiresAt = self::int($get('expiresAt', $rule->expiresAt));
		if ($expiresAt !== $rule->expiresAt && $expiresAt !== 0 && ($expiresAt <= $now || $expiresAt > $now + 3660 * self::DAY)) {
			throw new \InvalidArgumentException('The end date must be in the future');
		}
		$snoozedUntil = self::int($get('snoozedUntil', $rule->snoozedUntil));
		if ($snoozedUntil < 0 || $snoozedUntil > $now + 366 * self::DAY) {
			throw new \InvalidArgumentException('Notifications can be paused for up to one year');
		}

		return new Rule(
			userId: $rule->userId,
			fileId: $rule->fileId,
			events: $events,
			recursive: $isFolder && self::bool($get('recursive', $rule->recursive)),
			channels: $channels,
			repeatAfter: $repeatAfter,
			skipExtensions: self::extensions($get('skipExtensions', $rule->skipExtensions)),
			skipFolders: $isFolder ? self::folders($get('skipFolders', $rule->skipFolders)) : [],
			quietFrom: $quietFrom,
			quietTo: $quietTo,
			digest: $digest,
			digestAt: self::clock($get('digestAt', $rule->digestAt), false),
			timezone: $timezone,
			expiresAt: $expiresAt,
			snoozedUntil: $snoozedUntil <= $now ? 0 : $snoozedUntil,
		);
	}

	/** @return list<string> */
	public static function extensions(mixed $value): array {
		$result = [];
		foreach (self::list($value) as $item) {
			$extension = ltrim(mb_strtolower(trim((string)$item)), '*.');
			if ($extension === '') {
				continue;
			}
			if (mb_strlen($extension) > 40 || preg_match('~[/\\\\,\s\x00-\x1f]~', $extension) === 1) {
				throw new \InvalidArgumentException('Invalid file extension');
			}
			$result[$extension] = $extension;
		}
		return self::limit(array_values(array_map('strval', $result)));
	}

	/** @return list<string> */
	public static function folders(mixed $value): array {
		$result = [];
		foreach (self::list($value) as $item) {
			$path = trim(trim((string)$item), '/');
			if ($path === '') {
				continue;
			}
			if (mb_strlen($path) > 1000 || preg_match('~[\x00-\x1f\\\\]|(^|/)(\.{1,2})?(/|$)~', $path) === 1) {
				throw new \InvalidArgumentException('Invalid folder path');
			}
			$result[$path] = $path;
		}
		return self::limit(array_values(array_map('strval', $result)));
	}

	private static function limit(array $list): array {
		if (count($list) > self::MAX_LIST) {
			throw new \InvalidArgumentException('No more than 30 entries are allowed');
		}
		return $list;
	}

	private static function list(mixed $value): array {
		if (!is_array($value)) {
			throw new \InvalidArgumentException('A list is expected');
		}
		foreach ($value as $item) {
			if (!is_scalar($item)) {
				throw new \InvalidArgumentException('A list of texts is expected');
			}
		}
		return array_values($value);
	}

	private static function bool(mixed $value): bool {
		$bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		return $bool ?? throw new \InvalidArgumentException('Yes or no is expected');
	}

	private static function int(mixed $value): int {
		$int = filter_var($value, FILTER_VALIDATE_INT);
		return $int === false ? throw new \InvalidArgumentException('A whole number is expected') : $int;
	}

	private static function clock(mixed $value, bool $optional): string {
		if ($optional && $value === '') {
			return '';
		}
		if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) !== 1) {
			throw new \InvalidArgumentException('Invalid time of day');
		}
		return $value;
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCA\Watchdog\Model\Rule;

/** When may an email for a rule leave the house? All clock times are local to the subscriber. */
final class Schedule {
	/** Wait this long for more of the same before sending. */
	public const BURST_PAUSE = 90;
	/** But never keep a continuous stream waiting for longer than this. */
	public const BURST_LIMIT = 600;

	/** @return array{0:int,1:string} the earliest sending time and the kind of group to send with */
	public static function plan(Rule $rule, int $now, \DateTimeZone $zone): array {
		if ($rule->digest !== 'off') {
			$at = self::nextDigest($now, $rule->digest, $rule->digestAt, $zone);
			return [self::afterQuietHours($at, $rule, $zone), 'digest'];
		}
		$at = self::afterQuietHours($now, $rule, $zone);
		return $at > $now ? [$at, 'held'] : [$now + self::BURST_PAUSE, 'burst'];
	}

	/** Returns the given time, or the end of the quiet hours it falls into. */
	public static function afterQuietHours(int $time, Rule $rule, \DateTimeZone $zone): int {
		if ($rule->quietFrom === '' || $rule->quietTo === '') {
			return $time;
		}
		$local = (new \DateTimeImmutable('@' . $time))->setTimezone($zone);
		$clock = $local->format('H:i');
		$overnight = $rule->quietFrom > $rule->quietTo;
		$quiet = $overnight
			? $clock >= $rule->quietFrom || $clock < $rule->quietTo
			: $clock >= $rule->quietFrom && $clock < $rule->quietTo;
		if (!$quiet) {
			return $time;
		}
		if ($overnight && $clock >= $rule->quietFrom) {
			$local = $local->modify('+1 day');
		}
		return max($time, self::at($local, $rule->quietTo)->getTimestamp());
	}

	private static function nextDigest(int $now, string $mode, string $clock, \DateTimeZone $zone): int {
		$local = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
		if ($mode === 'hourly') {
			// Counted in real seconds, so the hour that repeats in autumn is no trap.
			return $now + 3600 - ((int)$local->format('i') * 60 + (int)$local->format('s'));
		}
		$today = self::at($local, $clock);
		return ($today->getTimestamp() > $now ? $today : self::at($local->modify('+1 day'), $clock))->getTimestamp();
	}

	private static function at(\DateTimeImmutable $day, string $clock): \DateTimeImmutable {
		[$hour, $minute] = explode(':', $clock);
		return $day->setTime((int)$hour, (int)$minute);
	}
}

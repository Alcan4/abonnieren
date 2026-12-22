<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Tests of the parts that need no Nextcloud. Run: php tests/Unit/run.php

use OCA\Watchdog\Model\FileEvent;
use OCA\Watchdog\Model\Rule;
use OCA\Watchdog\Service\AbonnierenImport;
use OCA\Watchdog\Service\RuleEditor;
use OCA\Watchdog\Service\Schedule;

spl_autoload_register(static function (string $class): void {
	$file = dirname(__DIR__, 2) . '/lib/' . str_replace('\\', '/', substr($class, strlen('OCA\\Watchdog\\'))) . '.php';
	if (is_file($file)) {
		require $file;
	}
});

$failed = 0;
function same(string $name, mixed $expected, mixed $actual): void {
	global $failed;
	if ($expected !== $actual) {
		$failed++;
		echo "FAIL $name\n  expected " . json_encode($expected) . "\n  got      " . json_encode($actual) . "\n";
	}
}
function refused(string $name, callable $code): void {
	try {
		$code();
		same($name, 'refused', 'accepted');
	} catch (\InvalidArgumentException) {
	}
}
function rule(mixed ...$settings): Rule {
	return new Rule(...['userId' => 'u', 'fileId' => 1, 'events' => 15, ...$settings]);
}

$berlin = new DateTimeZone('Europe/Berlin');
$at = static fn (string $time): int => (new DateTimeImmutable($time, $berlin))->getTimestamp();
$plan = static fn (Rule $rule, string $now): string => (new DateTimeImmutable('@' . Schedule::plan($rule, $at($now), $berlin)[0]))->setTimezone($berlin)->format('Y-m-d H:i:s');

// Schedule
$night = rule(quietFrom: '22:00', quietTo: '07:00');
same('outside quiet hours', '2027-01-10 12:01:30', $plan($night, '2027-01-10 12:00'));
same('before midnight', '2027-01-11 07:00:00', $plan($night, '2027-01-10 22:00'));
same('after midnight', '2027-01-10 07:00:00', $plan($night, '2027-01-10 06:59'));
same('end is not quiet', '2027-01-10 07:01:30', $plan($night, '2027-01-10 07:00'));
same('same day range', '2027-01-10 14:00:00', $plan(rule(quietFrom: '12:00', quietTo: '14:00'), '2027-01-10 13:00'));
same('night of the spring clock change', '2027-03-28 07:00:00', $plan($night, '2027-03-27 23:00'));
same('and it is an hour shorter', 7 * 3600, Schedule::plan($night, $at('2027-03-27 23:00'), $berlin)[0] - $at('2027-03-27 23:00'));
same('daily, later today', '2027-01-10 08:00:00', $plan(rule(digest: 'daily'), '2027-01-10 07:59'));
same('daily, tomorrow', '2027-01-11 08:00:00', $plan(rule(digest: 'daily'), '2027-01-10 08:00'));
same('hourly', '2027-01-10 09:00:00', $plan(rule(digest: 'hourly'), '2027-01-10 08:00:01'));
$repeatedHour = (new DateTimeImmutable('2027-10-31 00:30 UTC'))->getTimestamp();
same('hourly in the hour that repeats', $repeatedHour + 1800, Schedule::plan(rule(digest: 'hourly'), $repeatedHour, $berlin)[0]);
same('digest waits for quiet hours', '2027-01-11 07:00:00', $plan(rule(digest: 'daily', digestAt: '23:00', quietFrom: '22:00', quietTo: '07:00'), '2027-01-10 12:00'));

// Editing
$now = $at('2027-01-10 12:00');
$edit = static fn (array $input, ?Rule $rule = null, bool $folder = true): Rule => RuleEditor::apply($rule ?? rule(), $input, $folder, $now);
$full = rule(skipExtensions: ['bak'], skipFolders: ['A/B'], digest: 'daily', digestAt: '09:30', timezone: 'Asia/Tokyo', expiresAt: $now + 99, repeatAfter: 5, channels: 3, recursive: false);
same('missing settings keep their value', [...$full->toApi(), 'events' => ['delete']], $edit(['events' => ['delete']], $full)->toApi());
same('extensions are cleaned up', ['tmp', 'tar.gz', '7'], $edit(['skipExtensions' => [' *.TMP', 'tar.gz', '.tmp', '7', '']])->skipExtensions);
same('folders are cleaned up', ['A/B c', '2027'], $edit(['skipFolders' => ['/A/B c/', '2027', 'A/B c']])->skipFolders);
same('no uploads into a file', ['change'], $edit(['events' => ['upload', 'change']], null, false)->toApi()['events']);
same('an expired rule can be edited', $now - 5, $edit(['email' => true], rule(expiresAt: $now - 5))->expiresAt);
same('a pause that is over is cleared', 0, $edit([], rule(snoozedUntil: $now - 5))->snoozedUntil);
foreach ([
	'no events' => ['events' => []], 'unknown event' => ['events' => ['explode']], 'events as text' => ['events' => 'upload'],
	'nested list' => ['events' => [['upload']]], 'no channel' => ['email' => false, 'notification' => false],
	'half quiet hours' => ['quietFrom' => '10:00'], 'impossible time' => ['digestAt' => '24:00'], 'time as list' => ['quietFrom' => []],
	'time zone' => ['timezone' => 'Moon/Base'], 'end in the past' => ['expiresAt' => $now - 1], 'negative repeat' => ['repeatAfter' => -1],
	'path upwards' => ['skipFolders' => ['a/../b']], 'too many entries' => ['skipExtensions' => array_map(strval(...), range(100, 131))],
] as $name => $input) {
	refused($name, static fn () => $edit($input));
}
refused('only uploads for a file', static fn () => $edit(['events' => ['upload']], null, false));

// Filters
$filter = rule(skipFolders: ['Sub/Deep'], skipExtensions: ['bak', 'tar.gz']);
same('skipped folder', [true, true, false, false, false], array_map($filter->skipsFolder(...), [['Sub', 'Deep'], ['Sub', 'Deep', 'x'], ['Sub'], ['Sub', 'Deeper'], []]));
same('skipped names', [true, true, false, false], array_map($filter->skipsFileName(...), ['A.BAK', 'x.tar.gz', 'bak', 'x.gz']));

// Storage and import
$row = static fn (Rule $r): array => ['id' => 7, 'revision' => 'x', 'user_id' => $r->userId, 'file_id' => $r->fileId, 'events' => $r->events, 'is_recursive' => $r->recursive ? 1 : 0, 'channels' => $r->channels, 'options' => $r->optionsJson(), 'expires_at' => $r->expiresAt, 'snoozed_until' => $r->snoozedUntil];
same('a rule survives storage', $full->toApi(), Rule::fromRow($row($full))->toApi());
same('import from 1.0', rule(events: 9, recursive: true)->toApi(), AbonnierenImport::convert(['user_id' => 'u', 'node_id' => '1', 'event_mask' => '9', 'recursive' => 't'])->toApi());
same('import from 1.1.12', rule(events: FileEvent::ALL, recursive: false, channels: 3, repeatAfter: 60, skipExtensions: ['bak', 'tmp'], skipFolders: ['A/B', 'C'], quietFrom: '22:00', quietTo: '06:00', timezone: 'Europe/Vienna', digest: 'daily', digestAt: '09:00', expiresAt: 5, snoozedUntil: 6)->toApi(),
	AbonnierenImport::convert(['user_id' => 'u', 'node_id' => 1, 'event_mask' => 15, 'recursive' => false, 'debounce_seconds' => 60, 'excluded_extensions' => 'bak,tmp', 'channel_mask' => 3, 'quiet_start' => '22:00', 'quiet_end' => '06:00', 'quiet_timezone' => 'Europe/Vienna', 'digest_mode' => 'daily', 'digest_time' => '09:00', 'expires_at' => 5, 'snoozed_until' => 6, 'excluded_folders' => 'A/B,C'])->toApi());

echo $failed === 0 ? "All passed\n" : "$failed failed\n";
exit($failed === 0 ? 0 : 1);

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\BackgroundJob;

use OCA\Filebell\Service\RepeatGuard;
use OCA\Filebell\Service\RuleStore;
use OCA\Filebell\Service\UserFiles;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Removes rules whose file has been out of reach for a long time. Not right away:
 * a file may come back from the trash bin, and a share may be granted again.
 */
class CleanUp extends TimedJob {
	private const GRACE = 60 * 86400;

	public function __construct(
		ITimeFactory $time,
		private RuleStore $rules,
		private UserFiles $files,
		private RepeatGuard $guard,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$this->guard->forgetOld();
		$now = $this->time->getTime();
		$last = 0;
		while (($batch = $this->rules->after($last, 200)) !== []) {
			foreach ($batch as ['rule' => $rule, 'missingSince' => $missingSince]) {
				$last = $rule->id;
				try {
					$missing = $this->files->find($rule->userId, $rule->fileId) === null;
				} catch (\Throwable $e) {
					// Storage that is offline today says nothing about the file.
					$this->logger->info('Could not look up a subscribed file', ['app' => 'filebell', 'exception' => $e]);
					continue;
				}
				if ($missing && $missingSince > 0 && $missingSince <= $now - self::GRACE) {
					$this->rules->delete($rule->userId, $rule->fileId);
				} elseif ($missing !== ($missingSince > 0)) {
					$this->rules->setMissingSince($rule->id, $missing ? $now : 0);
				}
			}
		}
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCP\Files\IRootFolder;
use OCP\Files\Node;

/** Looks at files strictly through the eyes of one account. */
class UserFiles {
	public function __construct(private IRootFolder $root) {
	}

	/** Null when the file does not exist or the account has no access to it. */
	public function find(string $userId, int $fileId): ?Node {
		if ($fileId < 1) {
			return null;
		}
		return $this->root->getUserFolder($userId)->getFirstNodeById($fileId);
	}

	/** The path inside the account, such as /Projects/plan.odt. Null for anything outside "files". */
	public static function path(Node $node): ?string {
		$parts = explode('/', trim($node->getPath(), '/'), 3);
		if (count($parts) < 2 || $parts[1] !== 'files') {
			return null;
		}
		return '/' . ($parts[2] ?? '');
	}
}

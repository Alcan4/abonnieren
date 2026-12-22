<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Watchdog\Service;

use OCP\Files\Node;
use OCP\IRequest;
use OCP\IUserSession;

/** What the current web request says about who is acting and how. */
class RequestInfo {
	public function __construct(
		private IRequest $request,
		private IUserSession $session,
	) {
	}

	/** The account behind the action, or null for visitors and unknown sources. */
	public function actorId(Node $node): ?string {
		$userId = $this->session->getUser()?->getUID();
		if ($userId === null && class_exists(\OC_User::class)) {
			// Callbacks of some office suites set only the legacy session user.
			$legacy = \OC_User::getUser();
			$userId = is_string($legacy) && $legacy !== '' ? $legacy : null;
		}
		if ($userId === null && preg_match('~/remote\.php/direct/~', $this->path()) === 1) {
			// A direct link acts for the account that created it. Media players of
			// the mobile apps use these links all the time.
			$userId = explode('/', trim($node->getPath(), '/'))[0] ?: null;
		}
		return $userId;
	}

	/** Identifies the public link in use without revealing its token. */
	public function publicLink(): ?string {
		$found = preg_match('~/(?:public\.php/dav/files|remote\.php/dav/public-files|(?:index\.php/)?s)/([^/]+)~', $this->path(), $match);
		if ($found === 1) {
			return hash('sha256', $match[1]);
		}
		return preg_match('~/public\.php/webdav(/|$)~', $this->path()) === 1 ? 'webdav' : null;
	}

	/**
	 * Whether a person or client fetches a file, as opposed to the server reading
	 * it for a preview, an office document, a search index or a background job.
	 */
	public function isDownload(): bool {
		if ($this->request->getMethod() !== 'GET' || !$this->startsAtBeginning()) {
			return false;
		}
		return preg_match(
			'~/remote\.php/(webdav|files|direct|dav/files|dav/public-files)/'
			. '|/public\.php/(webdav|dav/files)(/|$)'
			. '|/s/[^/]+/download(/|$)'
			. '|/apps/files/ajax/download\.php$~',
			$this->path(),
		) === 1;
	}

	/** Seeking in a video or resuming a transfer sends more requests for the same download. */
	private function startsAtBeginning(): bool {
		$range = trim($this->request->getHeader('Range'));
		return $range === '' || preg_match('/^bytes\s*=\s*0*0-/i', $range) === 1;
	}

	private function path(): string {
		try {
			$path = parse_url($this->request->getRequestUri(), PHP_URL_PATH);
		} catch (\Throwable) {
			return '';
		}
		return is_string($path) ? rawurldecode($path) : '';
	}
}

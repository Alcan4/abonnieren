<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Model;

/** Someone to tell about an event, with the location as that person sees it. */
final class Recipient {
	public function __construct(
		public readonly Rule $rule,
		public readonly string $path,
	) {
	}
}

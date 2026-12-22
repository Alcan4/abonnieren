<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Watchdog contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var \OCP\IL10N $l */
?>
<div id="app-content" class="watchdog-page">
	<h2><?php p($l->t('My subscriptions')); ?></h2>
	<p class="watchdog-hint"><?php p($l->t('To add one, open the details of a file or folder in Files and choose the tab "Subscribe".')); ?></p>
	<watchdog-overview></watchdog-overview>
</div>

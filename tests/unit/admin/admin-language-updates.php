<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The languages screen names each language the toolbar counts as having an update, with an
 * Update button, where the toolbar link lands.
 *
 * DB-free.  Usage: php tests/unit/admin/admin-language-updates.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$enGb = array('pk_c_code' => 'en_GB', 's_name' => 'English (United Kingdom)');
$frFr = array('pk_c_code' => 'fr_FR', 's_name' => 'Français');

$notice = CAdminLanguages::updateNotice(array($enGb, $frFr), array('en_GB'));
check('a counted language gets a note where the toolbar link lands', str_contains($notice, 'id="language-updates"'));
check('...naming it', str_contains($notice, 'An update is ready for English (United Kingdom).'));
check(
    '...with an Update button that installs it',
    (bool) preg_match('~href="[^"]*\?page=languages&amp;action=import_locations&amp;language=en_GB&amp;CSRFName=[^"]+">Update</a>~', $notice)
);
check('...and no other language', !str_contains($notice, 'fr_FR') && !str_contains($notice, 'Français'));
pin('no pending update, no note', '', CAdminLanguages::updateNotice(array($enGb), array()));
pin('a pending code that is not installed is not shown', '', CAdminLanguages::updateNotice(array($enGb), array('en_US')));
pin('an unreadable pending list shows nothing', '', CAdminLanguages::updateNotice(array($enGb), null));

exit(harness_result());

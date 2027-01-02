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
 * A language the toolbar counts as having an update shows an "Update ready" badge in its row of
 * the languages table; the row's Update action installs it.
 *
 * DB-free.  Usage: php tests/unit/admin/admin-language-updates.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

check('a counted language gets the badge', str_contains(CAdminLanguages::updateBadge('en_GB', array('en_GB', 'fr_FR')), '>Update ready</span>'));
check('...in the update tint', str_contains(CAdminLanguages::updateBadge('en_GB', array('en_GB')), 'status-update'));
pin('a language with no update has no badge', '', CAdminLanguages::updateBadge('de_DE', array('en_GB')));
pin('no pending update, no badge', '', CAdminLanguages::updateBadge('en_GB', array()));
pin('an unreadable pending list shows nothing', '', CAdminLanguages::updateBadge('en_GB', null));

exit(harness_result());

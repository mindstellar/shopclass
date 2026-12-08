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
 * Draws one screen of the admin editors, for editor_screen() in tests/lib/editor-screens.php.
 *
 * Usage:  php tests/lib/editor-screen-child.php <database> <screen>
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/editor-screens.php';

[, $database, $screen] = $argv;
scratchdb_bootstrap($database)->select_db($database);
test_sign_in_admin(1);
echo render_screen($screen);

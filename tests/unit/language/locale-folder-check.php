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
 * Pins that the default language's folder is checked once per request, not on every language
 * lookup, and checked again after osc_reset_preferences().
 *
 * DB-free.  Usage: php tests/unit/language/locale-folder-check.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// A language whose folder is there for the first lookup only, and which the site does not list.
$folder = osc_translations_path() . 'xx_XX';
mkdir($folder, 0777, true);

harness_section('Default language folder');
$seen   = array();
$seen[] = _osc_enabled_locale('xx_XX', false);
rmdir($folder);
for ($i = 1; $i < 5; $i++) {
    $seen[] = _osc_enabled_locale('xx_XX', false);
}
pin('a language with its folder is kept', array_fill(0, 5, 'xx_XX'), $seen);
pin('the folder is checked once for five lookups: it is gone, the answer stays', 'xx_XX', _osc_enabled_locale('xx_XX', false));
pin('the admin side shares that check', 'xx_XX', _osc_enabled_locale('xx_XX', true));
_osc_enabled_locale('', false, true);
pin('a reset checks the folder again', 'en_US', _osc_enabled_locale('xx_XX', false));

exit(harness_result());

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
 * osc_mode_text() picks the shop or the classifieds wording, and the admin captcha
 * help path is built from the menu names.
 * Usage: php tests/unit/core/mode-text.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

osc_set_preference('site_mode', 'classifieds');

harness_section('mode text');
check('classifieds wording by default', osc_mode_text('Manage listings', 'Manage products') === 'Manage listings');
osc_set_preference('site_mode', 'shop');
check('shop wording in shop mode', osc_mode_text('Manage listings', 'Manage products') === 'Manage products');

harness_section('captcha help path');
check('it is in the always-loaded settings helpers', in_array('osclass/helpers/' . basename((string) (new ReflectionFunction('osc_admin_captcha_settings_path'))->getFileName()), \mindstellar\boot\Boot::HELPERS, true));
check('built from the menu names', osc_admin_captcha_settings_path() === 'Settings › Security › Captcha');
exit(harness_result());

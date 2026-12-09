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
 * The help under the "Require a CAPTCHA" boxes names the menu path that exists.
 * DB-free.  Usage: php tests/unit/admin/admin-captcha-help.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\form\CommentSettingsScreen;
use mindstellar\admin\form\KeywordBlockSettingsScreen;
use mindstellar\admin\ui\SettingsForm;

harness_section('captcha help');
foreach (array(KeywordBlockSettingsScreen::class, CommentSettingsScreen::class) as $screen) {
    $vars  = $screen::formVars();
    $html  = html_of(static fn () => SettingsForm::render(osc_settings_page($vars['id']), $vars['values'], $vars));
    $short = substr($screen, strrpos($screen, '\\') + 1);
    check($short . ' points at Spam and bots, Captcha', str_contains($html, 'configured under ' . osc_esc_html(osc_admin_captcha_settings_path()) . ';'));
    check($short . ' no longer names a menu entry that does not exist', str_contains($html, 'Require a CAPTCHA') && !str_contains($html, 'reCAPTCHA/Turnstile'));
}
exit(harness_result());

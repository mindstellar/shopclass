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
 * The Comments settings screen, drawn, notes that the theme shows no comments only when the theme
 * declared osc_add_theme_support('comments', false). DB-free. Usage: php tests/unit/content/comment-settings-theme-note.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\form\CommentSettingsScreen;
use mindstellar\theme\ThemeSupports;

osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);
$supports = ThemeSupports::getInstance();

// The screen declares a function, so it can be drawn once per process: each scenario draws it in a child.
if (getenv('OSC_TEST_COMMENTS_SCREEN') !== false) {
    $supports->reset();
    if (getenv('OSC_TEST_COMMENTS_SCREEN') !== 'undeclared') {
        $supports->add('comments', getenv('OSC_TEST_COMMENTS_SCREEN') === 'true');
    }
    echo test_admin_request(static fn () => (new CAdminSettingsComments())->doModel(), 'settings', 'comments')['html'];
    exit;
}
$screen = static fn (string $declared): string => (string) shell_exec('OSC_TEST_COMMENTS_SCREEN=' . $declared . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');

harness_section('theme comments support');

$supports->reset();
check('undeclared shows no note', !CommentSettingsScreen::themeHidesComments() && !str_contains($screen('undeclared'), 'comments-theme-note'));

$supports->add('comments');
check('true shows no note', !CommentSettingsScreen::themeHidesComments() && !str_contains($screen('true'), 'comments-theme-note'));

$supports->reset();
$supports->add('comments', false);
check('false shows the note', CommentSettingsScreen::themeHidesComments());
check('the screen shows it', str_contains($screen('false'), 'The active theme shows no comments, so these settings have no visible effect.'));

exit(harness_result());

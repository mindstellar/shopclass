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
 * The note box script (assets/osclass/role-note.js) in headless Chrome, over the real note part and the real
 * default styles: the counter follows typing, picking Member or an open role hides the box, picking an ask role
 * shows it, and with scripts off every box is visible and posts.
 *
 * Usage:  php tests/unit/user/role-note-script.php
 */

use mindstellar\user\AccountInput;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoles;

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/chrome-session.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

if (test_browser() === '' || test_puppeteer() === '') {
    if ((string) getenv('CI') !== '') {
        check('a browser is available to drive the script', false, 'no Chrome or Chromium, or no node and puppeteer-core');
    }
    echo "  (skipped: no Chrome or Chromium, or no node and puppeteer-core, on this machine)\n";
    exit(harness_result());
}

$accent = '#0b7269';
$band   = '#ffffff';
ob_start();
require ABS_PATH . 'oc-includes/osclass/gui/page-style.php';
$style = (string) ob_get_clean();

role_kit_load();
osc_add_hook(UserRoles::HOOK, static fn () => osc_register_user_role('writer', ['label' => 'Writer']));
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('writer', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
osc_reset_preferences();
ob_start();
require ABS_PATH . 'oc-includes/osclass/gui/account/user-register-content.php';
$form = (string) preg_replace('#<script[^>]*role-note\.js[^>]*></script>#', '', (string) ob_get_clean());
check('notes identify the role without scripts', str_contains($form, '<noscript>Teacher') && str_contains($form, '<noscript>Writer'));
$dir  = test_temp_dir('role-note-script');
$page = $dir . 'page.html';
file_put_contents($page, '<!doctype html><html><head><meta charset="utf-8">' . $style . '</head><body class="oe-page">'
    . $form . '<script src="file://' . ABS_PATH . 'oc-includes/assets/osclass/role-note.js"></script></body></html>');

$r = json_decode(chrome_session_run(__DIR__ . '/../../lib/role-note-driver.mjs', array($page)), true);
check('the browser run produced a reading', is_array($r) && isset($r['start']), is_array($r) ? '' : 'got: ' . substr((string) json_encode($r), 0, 300));
$r = is_array($r) ? $r : array();

harness_section('with the script');
pin('Member is picked: no note box, no start line', array(false, false), array($r['start']['teacherBox'] ?? null, $r['start']['okLine'] ?? null));
pin('typing three characters moves the counter', '3 / 500', $r['typed']['counter'] ?? null);
pin('an ask role shows its box and posts its note', array(true, array('Ab' . "\u{e9}")), array($r['teacher']['teacherBox'] ?? null, $r['teacher']['posted'] ?? null));
pin('an open role hides the box, shows its line and posts no note', array(false, true, array()), array($r['employer']['teacherBox'] ?? null, $r['employer']['okLine'] ?? null, $r['employer']['posted'] ?? null));
pin('Member hides the box again and posts no note', array(false, false, array()), array($r['member']['teacherBox'] ?? null, $r['member']['okLine'] ?? null, $r['member']['posted'] ?? null));

harness_section('with scripts off');
pin('every box and line is visible', [true, true, true], [
    $r['noScript']['teacherBox'] ?? null, $r['noScript']['writerBox'] ?? null, $r['noScript']['okLine'] ?? null,
]);
parse_str($r['noScript']['query'] ?? '', $fields);
pin('the browser posts both notes separately', ['teacher' => 'My course', 'writer' => 'My story'], $fields['signup_role_note'] ?? null);
pin('the picked role keeps its own note', 'My course', AccountInput::signUpFromArray($fields)['signup_role_note']);

exit(harness_result());

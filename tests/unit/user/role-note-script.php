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

require_once __DIR__ . '/../../lib/boot.php';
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

/** The note part for one role, with its script tag swapped for the file in this checkout. */
function role_note_box(string $role): string
{
    $roleNote = array('name' => 'signup_role_note', 'role' => $role, 'hint' => 'What you teach.');
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/account/parts/role-note.php';

    return (string) preg_replace('#<script[^>]*role-note\.js[^>]*></script>#', '', (string) ob_get_clean());
}

$accent = '#0b7269';
$band   = '#ffffff';
ob_start();
require ABS_PATH . 'oc-includes/osclass/gui/page-style.php';
$style = (string) ob_get_clean();

$GLOBALS['oe_role_note_seq'] = 0;
$radio = static fn (string $value, string $label, bool $on = false): string => '<label class="oe-role-choice"><input type="radio" name="signup_role" value="'
    . $value . '"' . ($on ? ' checked' : '') . '><b>' . $label . '</b></label>';
$dir  = test_temp_dir('role-note-script');
$page = $dir . 'page.html';
file_put_contents($page, '<!doctype html><html><head><meta charset="utf-8">' . $style . '</head><body class="oe-page"><form>'
    . '<fieldset class="oe-role-pick">' . $radio('member', 'Member', true) . $radio('teacher', 'Teacher') . $radio('employer', 'Employer') . '</fieldset>'
    . role_note_box('teacher')
    . '<p class="oe-role-ok" data-role-ok="employer">You can start right away.</p>'
    . '</form><script src="file://' . ABS_PATH . 'oc-includes/assets/osclass/role-note.js"></script></body></html>');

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
pin('every box and line is visible', array(true, true), array($r['noScript']['teacherBox'] ?? null, $r['noScript']['okLine'] ?? null));
pin('the note posts', 1, count($r['noScript']['posted'] ?? array()));

exit(harness_result());

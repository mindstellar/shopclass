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
 * The role request note box (gui/account/parts/role-note.php), drawn with the real helpers: what it
 * prints for the values it is given, that hostile text is escaped, and that two boxes get their own ids.
 *
 * DB-free.  Usage:  php tests/unit/user/role-note-part.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

/** The part's markup for one set of values. */
function role_note_draw(array $roleNote): string
{
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/account/parts/role-note.php';

    return (string) ob_get_clean();
}

harness_section('what the box prints');

$GLOBALS['oe_role_note_seq'] = 0;
$evil = '<img src=x onerror=alert(1)>';
$html = role_note_draw(array(
    'name' => 'signup_role_note', 'role' => 'teacher', 'hint' => $evil, 'label' => $evil . ' label',
    'check' => $evil . ' check', 'error' => $evil . ' error', 'value' => '<script>alert(2)</script>',
));
check('the hint is escaped', str_contains($html, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($html, $evil));
check('the label is escaped', str_contains($html, '&lt;img src=x onerror=alert(1)&gt; label'));
check('the check line is escaped', str_contains($html, '&lt;img src=x onerror=alert(1)&gt; check'));
check('the error is escaped', str_contains($html, '&lt;img src=x onerror=alert(1)&gt; error'));
check('a kept note is escaped inside the textarea', str_contains($html, '&lt;script&gt;alert(2)&lt;/script&gt;</textarea>') && !str_contains($html, '<script>alert(2)'));
check('a theme passing the old sign-up name gets a separate field per role', str_contains($html, 'name="signup_role_note[teacher]"'));
check('the note is limited to 500 characters', str_contains($html, 'maxlength="500"'));
check('the box belongs to its role', str_contains($html, 'data-role-note="teacher"'));
check('the counter starts at the length of the kept note', str_contains($html, '25 / 500'));

$plain = role_note_draw(array('name' => 'role_note'));
check('without a hint, the default label and check line print', str_contains($plain, 'Tell us about yourself') && str_contains($plain, 'The site checks this before you can start.'));
check('the note is marked optional', str_contains($plain, '(optional)'));
check('no error line without an error', !str_contains($plain, 'oe-field-error'));
check('another field name is kept', str_contains($plain, 'name="role_note"'));

harness_section('two boxes on one page');

$GLOBALS['oe_role_note_seq'] = 0;
$one = role_note_draw(array('name' => 'a'));
$two = role_note_draw(array('name' => 'b'));
preg_match_all('/\bid="([^"]+)"/', $one . $two, $ids);
check('every id is unique across both boxes', count($ids[1]) === count(array_unique($ids[1])), implode(',', $ids[1]));
check('each label points at its own textarea', preg_match('/for="([^"]+)"/', $two, $f) === 1 && str_contains($two, 'id="' . $f[1] . '"'));
check('the script is added once, not once per box', substr_count($one . $two, 'role-note.js') === 1);

require_once __DIR__ . '/../../lib/role-kit.php';
role_kit_load();
$legacy = role_note_draw(['name' => 'signup_role_note', 'role' => 'teacher']);
check('theme fields without an explicit role label identify the role without scripts', str_contains($legacy, '<noscript>Teacher'));

exit(harness_result());

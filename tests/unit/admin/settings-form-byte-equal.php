<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Modern's form parts print the same bytes as the markup core printed before them, and fire
 * the same hooks in the same order, for every registered core settings page and for declared
 * plugin and theme pages with every field kind (translated over three locales, depends,
 * affixes, a stored secret, a rejected save with field errors).
 *
 * Each form is drawn in its own process, new and old, against one seeded scratch database,
 * with no header title, the first group's title and another title. Run it in shop mode too:
 * OSC_TEST_SITE_MODE=shop php tests/unit/admin/settings-form-byte-equal.php
 *
 * Usage:  php tests/unit/admin/settings-form-byte-equal.php
 * Env:    DRIFT_DB_HOST DRIFT_DB_PORT DRIFT_DB_USER DRIFT_DB_PASS
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';

define('SCRATCH', scratchdb_name('osc_settings_form_byte_equal'));

$db = scratchdb_session(SCRATCH);
seed_locale($db);
seed_locale($db, 'es_ES', 'Spanish');
seed_locale($db, 'fr_FR', 'French');
seed_currency($db);
$adminId = seed_admin($db, 'ada');
foreach (array(
    'version'         => OSCLASS_VERSION,
    'pageTitle'       => 'Bikes "r" us <b>',
    'contactEmail'    => 'owner@example.test',
    'billing_enabled' => '1',
    'billing_currency' => 'USD',
    'messaging_enabled' => '1',
) as $name => $value) {
    osc_set_preference($name, $value);
}

/**
 * Run children, a few at a time.
 *
 * @param array<string,list<string>> $jobs key => child arguments
 *
 * @return array<string,array{html:string,hooks:list<string>}|string> key => decoded output, or the raw text when it is not JSON
 */
function run_children(array $jobs): array
{
    $script  = __DIR__ . '/../../lib/settings-form-render-child.php';
    $pending = $jobs;
    $running = array();
    $out     = array();
    while ($pending !== array() || $running !== array()) {
        while (count($running) < 4 && $pending !== array()) {
            $key  = array_key_first($pending);
            $args = array_shift($pending);
            $file = tempnam(sys_get_temp_dir(), 'sfb');
            $cmd  = array_merge(array(PHP_BINARY, '-d', 'display_errors=stderr', $script, SCRATCH), $args);
            $proc = proc_open($cmd, array(1 => array('file', $file, 'w'), 2 => array('file', $file . '.err', 'w')), $pipes);
            $running[$key] = array($proc, $file);
        }
        foreach ($running as $key => [$proc, $file]) {
            if (!proc_get_status($proc)['running']) {
                proc_close($proc);
                $raw        = (string) file_get_contents($file);
                $decoded    = json_decode($raw, true);
                $out[$key]  = is_array($decoded) ? $decoded : $raw . (string) file_get_contents($file . '.err');
                @unlink($file);
                @unlink($file . '.err');
                unset($running[$key]);
            }
        }
        usleep(10000);
    }

    return $out;
}

/** Where two strings first differ, with some text around it. */
function first_difference(string $a, string $b): string
{
    $at = 0;
    $max = min(strlen($a), strlen($b));
    while ($at < $max && $a[$at] === $b[$at]) {
        $at++;
    }

    return 'at byte ' . $at . ': ...' . substr($a, max(0, $at - 60), 140) . '... vs ...' . substr($b, max(0, $at - 60), 140) . '...';
}

/**
 * Draw each case both ways and pin the markup and the hook order equal.
 *
 * @param array<string,array{string,string}> $cases label => [scenario, header]
 *
 * @return array<string,string> label => the new markup
 */
function compare(array $cases): array
{
    $html = array();
    $jobs = array();
    foreach ($cases as $label => [$scenario, $header]) {
        foreach (array('legacy', 'new') as $mode) {
            $jobs[$mode . '|' . $label] = array($mode, $scenario, $header, (string) $GLOBALS['adminId']);
        }
    }
    $done = run_children($jobs);
    foreach ($cases as $label => $case) {
        $old = $done['legacy|' . $label];
        $new = $done['new|' . $label];
        if (!is_array($old) || !is_array($new)) {
            check($label . ': both drew', false, substr(is_array($old) ? (string) json_encode($new) : (string) $old, 0, 400));
            continue;
        }
        $html[$label] = $new['html'];
        check($label . ' is not empty', strlen($old['html']) > 20);
        check($label . ': same bytes', $old['html'] === $new['html'], first_difference($old['html'], $new['html']));
        pin($label . ': same hooks', $old['hooks'], $new['hooks']);
    }

    return $html;
}

harness_section('every registered core page');
$ids = run_children(array('list' => array('new', 'list', 'none', (string) $adminId)))['list'];
check('the core pages are registered', is_array($ids) && count($ids) > 20);
$cases = array();
foreach ((array) $ids as $i => $id) {
    $cases['core ' . $id] = array('core:' . $id, 'none');
    $cases['core ' . $id . ' (header = first title)'] = array('core:' . $id, 'same');
    if ($i % 3 === 0) {
        $cases['core ' . $id . ' (other header)'] = array('core:' . $id, 'other');
        $cases['core ' . $id . ' (titles off)'] = array('core:' . $id . ':notitle', 'none');
    }
}
compare($cases);

harness_section('two forms on one screen');
compare(array('sitemap and robots' => array('sitemap', 'none')));

harness_section('declared plugin and theme pages through core\'s page view');
$pages = compare(array(
    'plugin page with every kind'   => array('declared', 'none'),
    'theme page with every kind'    => array('theme', 'none'),
    'rejected save with errors'     => array('declared-rejected', 'none'),
));

foreach (array('field-c_text', 'field-c_email', 'field-c_num', 'field-c_color', 'field-c_secret', 'field-c_area', 'field-c_select', 'field-c_radio', 'field-c_check', 'field-c_hidden', 'field-c_image', 'field-c_modes', 'custom-out', 'field-translate', 'data-osc-depends', 'osc-section-intro', 'bi-exclamation-triangle', 'aria-invalid') as $needle) {
    $page = $needle === 'aria-invalid' ? 'rejected save with errors' : 'plugin page with every kind';
    check('the declared page draws ' . $needle, str_contains($pages[$page], $needle));
}

exit(harness_result());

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
 * Plugins add finder rows on `admin_finder_rows`: an old-style callback and a typed listener
 * both reach the event, and bad rows are refused.
 *
 * Usage: php tests/unit/admin/admin-finder-event.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\finder\event\FinderRowsCollecting;
use mindstellar\boot\CoreServices;

$base = osc_admin_base_url(true);

$errors = tempnam(sys_get_temp_dir(), 'finder');
ini_set('error_log', $errors);

osc_add_filter('admin_finder_rows', static function ($event) use ($base) {
    $event->addAction('Old action', $base . '?page=plugins&action=add', path: 'Plugins', aliases: 'upload', priority: 2, moderator: true);

    return $event;
});
CoreServices::dispatcher()->listen(FinderRowsCollecting::class, static function (FinderRowsCollecting $event): void {
    $event->addHelp('Typed help', 'https://example.org/docs/', aliases: 'guide', priority: 1);
});

harness_section('Two ways in');
$event = CoreServices::dispatcher()->dispatch(new FinderRowsCollecting());
check('an old callback adds an action', count($event->actions()) === 1 && $event->actions()[0]['label'] === 'Old action');
check('its fields are kept', $event->actions()[0]['priority'] === 2 && $event->actions()[0]['moderator'] === true && $event->actions()[0]['path'] === 'Plugins');
check('a typed listener adds help', count($event->help()) === 1 && $event->help()[0]['url'] === 'https://example.org/docs/');
check('the defaults are null priority and not for moderators', (function () use ($base) {
    $e = new FinderRowsCollecting();
    $e->addAction('A', $base . '?page=x');
    $e->addHelp('H', 'https://example.org/');

    return $e->actions()[0]['priority'] === null && $e->actions()[0]['moderator'] === false && $e->help()[0]['priority'] === null;
})());

harness_section('Refused rows');
$e = new FinderRowsCollecting();
$e->addAction('', $base . '?page=x');
$e->addAction('   ', $base . '?page=x');
$e->addAction('JS', 'javascript:alert(1)');
$e->addAction('Other host', 'https://evil.example/oc-admin/index.php?page=x');
$e->addAction('Prefix trick', str_replace('//localhost/', '//localhost.evil.example/', osc_admin_base_url()));
$e->addAction('Space', $base . '?page=x y');
$e->addAction('Priority zero', $base . '?page=x', '', '', 0);
$e->addAction('Negative', $base . '?page=x', '', '', -3);
check('no bad action got in', $e->actions() === []);
$e->addHelp('', 'https://example.org/');
$e->addHelp('Plain http', 'http://example.org/');
$e->addHelp('JS', 'javascript:alert(1)');
$e->addHelp('Bare scheme', 'https://');
$e->addHelp('Priority zero', 'https://example.org/', '', 0);
check('no bad help got in', $e->help() === []);
check('refusals are logged', substr_count((string) file_get_contents($errors), 'cannot be added') === 13);

harness_section('Labels');
$e = new FinderRowsCollecting();
$e->addAction('<b>New</b> <script>x</script>thing', $base . '?page=x', '<i>Path</i>', '<u>words</u>');
$e->addHelp('<a href="#">Help</a>', 'https://example.org/', '<b>alias</b>');
check('tags are stripped from an action', $e->actions()[0]['label'] === 'New xthing' && $e->actions()[0]['path'] === 'Path' && $e->actions()[0]['aliases'] === 'words');
check('tags are stripped from help', $e->help()[0]['label'] === 'Help' && $e->help()[0]['aliases'] === 'alias');

@unlink($errors);
exit(harness_result());

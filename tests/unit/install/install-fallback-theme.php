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
 * Pins the installer's Storefront fallback: it installs the newest catalogue release this core
 * can run, does nothing when the theme is already on disk, and fails quietly when no release fits.
 *
 * DB-free, with a fake fetcher.  Usage: php tests/unit/install/install-fallback-theme.php
 */

define('OSCLASS_VERSION', '7.1.0');
define('CONTENT_PATH', sys_get_temp_dir() . '/fallback-theme-' . getmypid() . '/');
mkdir(CONTENT_PATH . 'themes', 0777, true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/install-page.php';

// The storefront unit writes to the session, which must start before any output.
Session::getInstance()->session_start();

$release = static fn (string $version, string $requires = '7.0.0'): array => array(
    'version' => $version, 'requires' => $requires, 'requires_php' => '8.0', 'url' => 'https://github.com/x/' . $version . '.zip', 'sha256' => str_repeat('a', 64),
);
$asked = array();
$ok    = static function (array $entry) use (&$asked): array {
    $asked[] = $entry['version'];

    return array('ok' => true, 'message' => '');
};

harness_section('from the catalogue');
check('installs when a release fits', install_fallback_theme(array($release('2.1.0'), $release('2.2.0')), $ok) === true);
check('it picks the newest', $asked === array('2.2.0'));

$asked = array();
check('a release this core cannot run is skipped', install_fallback_theme(array($release('3.0.0', '9.0.0'), $release('2.2.0')), $ok) && $asked === array('2.2.0'));

$asked = array();
check('no release fits: false, nothing fetched', install_fallback_theme(array($release('3.0.0', '9.0.0')), $ok) === false && $asked === array());
check('an empty catalogue: false', install_fallback_theme(array(), $ok) === false);
check('a failed install: false', install_fallback_theme(array($release('2.2.0')), static fn (array $e): array => array('ok' => false, 'message' => 'x')) === false);

harness_section('already on disk');
mkdir(CONTENT_PATH . 'themes/storefront');
$asked = array();
check('nothing is fetched', install_fallback_theme(array($release('2.2.0')), $ok) === true && $asked === array());

check('the storefront unit uses it, so a copy on disk passes', install_storefront_unit()['status'] === true);

harness_section('the done page');
$done = html_of(static function (): void {
    $data      = array('s_email' => 'owner@example.test', 'admin_user' => 'admin', 'password' => 'pw');
    $ins_later = array();
    $password  = 'pw';
    include LIB_PATH . 'osclass/installer/gui/install-finish.php';
});
check('is drawn', str_contains($done, 'ins-done-head'));
check('links to no pinned theme download', !str_contains($done, 'releases/download') && !str_contains($done, '1.2.0'));
rmdir(CONTENT_PATH . 'themes/storefront');
rmdir(CONTENT_PATH . 'themes');
rmdir(CONTENT_PATH);
exit(harness_result());

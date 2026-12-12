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
 * The theme catalogue names a child theme's parent, and leaves a plain theme's parent empty.
 *
 * Usage: php tests/unit/market/catalog-parent-theme.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

$root = sys_get_temp_dir() . '/catalog-parent-' . getmypid();
$out  = $root . '-out';

$themes = [
    'child-theme' => "Theme Name: Child\nVersion: 1.0.0\nParent Theme: storefront\n",
    'plain-theme' => "Theme Name: Plain\nVersion: 1.0.0\n",
    'odd-theme'   => "Theme Name: Odd\nVersion: 1.0.0\nParent Theme: ../evil\n",
];
foreach ($themes as $slug => $header) {
    mkdir($root . '/themes/' . $slug, 0777, true);
    file_put_contents($root . '/themes/' . $slug . '/index.php', "<?php\n/*\n" . $header . "*/\n");
    file_put_contents($root . '/themes/' . $slug . '/shopclass.json', json_encode([
        'slug' => $slug, 'type' => 'theme', 'categories' => ['general'], 'short_description' => 'A theme.',
    ]));
}

shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ABS_PATH . 'tools/ci/build-catalog.php')
    . ' --type=theme --root=' . escapeshellarg($root) . ' --out=' . escapeshellarg($out)
    . ' --core-version=7.2.0 --offline 2>&1');

$index = json_decode((string) @file_get_contents($out . '/v1/index.json'), true) ?: [];
$bySlug = array_column($index, null, 'slug');

harness_section('the index names the parent theme');
check('a child theme carries its parent', ($bySlug['child-theme']['parent_theme'] ?? 'missing') === 'storefront');
check('a theme with no parent has none', array_key_exists('parent_theme', $bySlug['plain-theme'] ?? []) && $bySlug['plain-theme']['parent_theme'] === null);
check('a parent that is not a package name is dropped', array_key_exists('parent_theme', $bySlug['odd-theme'] ?? []) && $bySlug['odd-theme']['parent_theme'] === null);

harness_section('the package file names the parent theme');
foreach (['child-theme' => 'storefront', 'plain-theme' => null] as $slug => $parent) {
    $pkg = json_decode((string) @file_get_contents($out . '/v1/packages/' . $slug . '.json'), true) ?: [];
    check($slug . ' package file', array_key_exists('parent_theme', $pkg) && $pkg['parent_theme'] === $parent);
}

shell_exec('rm -rf ' . escapeshellarg($root) . ' ' . escapeshellarg($out));

exit(harness_result());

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
 * Pins which "Tested up to" values tools/package-lint.php accepts.
 *
 * Usage: php tests/unit/market/package-lint-compat-fields.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

$lint = static function (string $tested): array {
    $dir = sys_get_temp_dir() . '/lint-compat-' . getmypid() . '/demo';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/index.php', "<?php\n/*\nPlugin Name: Demo\nPlugin URI: https://example.test\n"
        . "Description: Demo.\nVersion: 1.0.0\nAuthor: Demo\nAuthor URI: https://example.test\nShort Name: demo\n"
        . "Requires Shopclass: 7.0\nTested up to: {$tested}\nRequires PHP: 8.2\n*/\n");
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ABS_PATH . 'tools/package-lint.php')
        . ' --type=plugin --core=7.2.0 --json --compat=' . escapeshellarg(ABS_PATH . 'oc-includes/classes/market/Compatibility.php')
        . ' ' . escapeshellarg($dir);
    $out = json_decode((string) shell_exec($cmd), true);
    array_map('unlink', glob($dir . '/*'));
    @rmdir($dir);
    @rmdir(dirname($dir));

    return array_column($out['findings'] ?? $out['errors'] ?? array(), 'code');
};

foreach (array('7.2', '6.4', '7.1.3') as $tested) {
    pin("\"Tested up to: {$tested}\" is a valid version", false, in_array('COMPAT_FIELD_INVALID', $lint($tested), true));
}
pin('"Tested up to: soon" is not a version', true, in_array('COMPAT_FIELD_INVALID', $lint('soon'), true));
exit(harness_result());

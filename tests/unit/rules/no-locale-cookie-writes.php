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
 * Core never writes $_COOKIE['oc_userLocale']: the URL decides the language, and a switch inside
 * a request goes through RequestLocale.
 *
 * DB-free.  Usage: php tests/unit/rules/no-locale-cookie-writes.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

/**
 * The lines of $src that assign to $_COOKIE['oc_userLocale'], 1-based.
 *
 * @return int[]
 */
function locale_cookie_writes(string $src): array
{
    $tokens = array_values(array_filter(
        token_get_all($src),
        static fn ($t): bool => !is_array($t) || !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)
    ));
    $lines = array();
    foreach ($tokens as $i => $t) {
        if (!is_array($t) || $t[0] !== T_VARIABLE || $t[1] !== '$_COOKIE') {
            continue;
        }
        $key  = $tokens[$i + 2] ?? null;
        $next = $tokens[$i + 4] ?? null;
        $op   = is_array($next) ? $next[1] : $next;
        if (($tokens[$i + 1] ?? null) === '[' && is_array($key) && trim($key[1], '\'"') === 'oc_userLocale'
            && ($tokens[$i + 3] ?? null) === ']' && in_array($op, array('=', '??='), true)
        ) {
            $lines[] = $t[2];
        }
    }

    return $lines;
}

harness_section('The scan');

pin('catches an assignment', array(1), locale_cookie_writes("<?php \$_COOKIE['oc_userLocale'] = \$lang;"));
pin('catches ??=', array(1), locale_cookie_writes('<?php $_COOKIE["oc_userLocale"] ??= "x";'));
pin('lets a read through', array(), locale_cookie_writes("<?php \$a = \$_COOKIE['oc_userLocale'] ?? null;"));
pin('lets a comparison through', array(), locale_cookie_writes("<?php if (\$_COOKIE['oc_userLocale'] == 'x') {}"));

harness_section('Core files');

$files = array_merge(glob(ABS_PATH . '*.php') ?: array());
foreach (array('oc-includes', 'oc-admin') as $root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABS_PATH . $root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), '/oc-includes/vendor/')) {
            $files[] = $file->getPathname();
        }
    }
}
$found = array();
foreach ($files as $path) {
    foreach (locale_cookie_writes((string) file_get_contents($path)) as $line) {
        $found[] = substr($path, strlen(ABS_PATH)) . ':' . $line;
    }
}
check('the scan reads core', count($files) > 500, (string) count($files));
pin('no core file writes $_COOKIE[\'oc_userLocale\']', array(), $found);

exit(harness_result());

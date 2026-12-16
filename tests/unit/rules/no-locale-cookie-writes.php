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
 * Core never names the retired `oc_userLocale` cookie: no write through $_COOKIE, Cookie::write()
 * or setcookie(), and no read. The URL decides the language.
 *
 * DB-free.  Usage: php tests/unit/rules/no-locale-cookie-writes.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

/**
 * The lines of $src whose PHP code names the `oc_userLocale` cookie, 1-based. Comments do not count.
 *
 * @return int[]
 */
function locale_cookie_writes(string $src): array
{
    $lines = array();
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML), true)
            && str_contains($t[1], 'oc_userLocale')
        ) {
            $lines[] = $t[2];
        }
    }

    return $lines;
}

harness_section('The scan');

pin('catches an assignment', array(1), locale_cookie_writes("<?php \$_COOKIE['oc_userLocale'] = \$lang;"));
pin('catches Cookie::write()', array(1), locale_cookie_writes("<?php Cookie::write('oc_userLocale', \$lang, time() + 86400);"));
pin('catches setcookie()', array(1), locale_cookie_writes('<?php setcookie("oc_userLocale", $lang);'));
pin('catches a read', array(1), locale_cookie_writes("<?php \$a = \$_COOKIE['oc_userLocale'] ?? null;"));
pin('lets a comment through', array(), locale_cookie_writes("<?php // the oc_userLocale cookie is gone"));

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
pin('no core file names the oc_userLocale cookie', array(), $found);

exit(harness_result());

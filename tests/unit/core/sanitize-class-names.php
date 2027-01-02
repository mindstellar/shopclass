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
 * Sanitize::classNames() keeps only plain CSS class names.
 *
 * Usage:  php tests/unit/core/sanitize-class-names.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}

require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\utility\Sanitize;

pin('valid names are kept', 'a b-c d_e', Sanitize::classNames('a b-c d_e'));
pin('extra spaces are collapsed', 'a b', Sanitize::classNames("  a \t b  "));
pin('a leading digit is dropped', 'a', Sanitize::classNames('1x a'));
pin('quotes are dropped', 'ok', Sanitize::classNames('a"b ok'));
pin('an attribute is dropped', 'ok', Sanitize::classNames('onclick=x ok'));
pin('tags are dropped', 'ok', Sanitize::classNames('<x> ok'));
pin('a semicolon is dropped', 'ok', Sanitize::classNames('a;b ok'));
pin('a leading dash is dropped', 'ok', Sanitize::classNames('-x ok'));
pin('duplicates are removed', 'a b', Sanitize::classNames('a b a'));
pin('empty stays empty', '', Sanitize::classNames(''));

$long = implode(' ', array_fill(0, 30, 'abcdefghi'));
$cut  = Sanitize::classNames($long);
pin('long input is cut at 100 characters', true, strlen($cut) <= 100);
pin('the cut falls between names', true, $cut !== '' && !preg_match('/\s$/', $cut));
$many = implode(' ', array_map(static fn ($i) => 'abcdefghi' . $i, range(1, 30)));
pin('only whole names remain', true, count(array_filter(explode(' ', Sanitize::classNames($many)), static fn ($t) => strlen($t) !== 10)) === 0);

exit(harness_result());

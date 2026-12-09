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
 * Rules for core's comments block: no HTML comment reaches the browser, every .oe-* class the
 * partial emits is styled by its stylesheet, and every rule there is :where(), so a theme
 * restyles with one class. What the block draws and does is
 * tests/models/content/item-comments-view.php.
 *
 * DB-free and source-level.  Usage:  php tests/unit/content/item-comments-view.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}

require_once __DIR__ . '/../../lib/harness.php';

$guiDir  = ABS_PATH . 'oc-includes/osclass/gui/';
$content = $guiDir . 'item-comments-content.php';
$style   = $guiDir . 'item-comments-style.php';

$src = file_get_contents($content);
$css = file_get_contents($style);

harness_section('the published class vocabulary');
// Rationale must never reach the browser: an HTML comment renders, a PHP one does
// not, and the two look alike in a template.
check('no HTML comment in the partial', strpos($src, '<!--') === false);

preg_match_all('/class="([^"]*)"/', $src, $cm);
$emitted = array();
foreach ($cm[1] as $attr) {
    foreach (preg_split('/\s+/', trim($attr)) as $token) {
        if (strpos($token, 'oe-') === 0) {
            $emitted[$token] = true;
        }
    }
}
$emitted = array_keys($emitted);
sort($emitted);
check('the partial emits .oe-* classes at all', $emitted !== array());
foreach ($emitted as $class) {
    // .oe-field, .oe-label and .oe-actions are shared with the core page vocabulary and
    // are styled there; the rest are this block's own.
    if (in_array($class, array('oe-field', 'oe-label', 'oe-actions'), true)) {
        continue;
    }
    check("the stylesheet covers .{$class}", strpos($css, '.' . $class) !== false);
}

harness_section('the defaults stay overridable');
// Every rule is :where(), which contributes nothing to specificity, so a theme
// restyles the block with a single class and no !important.
// Only the CSS itself: the file is a PHP template, and its header would otherwise
// read as a selector.
preg_match('/<style>(.*?)<\/style>/s', $css, $block);
$rules = preg_match_all('/^([^@\s][^{]*)\{/m', $block[1] ?? '', $rm) ? array_map('trim', $rm[1]) : array();
check('the stylesheet has rules', $rules !== array());
foreach ($rules as $selector) {
    check("zero-specificity selector: {$selector}", strpos($selector, ':where(') === 0);
}

exit(harness_result());

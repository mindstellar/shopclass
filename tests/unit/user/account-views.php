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
 * Rules for core's fallback account pages, and the flash message they print. The class names the
 * partials emit are a published contract: each is styled by core and documented in
 * docs/site/developers/account-pages.md. No partial carries an HTML comment, and the "You are
 * writing as" line lives in one file. tests/models/user/account-pages.php draws the pages.
 *
 * DB-free.  Usage:  php tests/unit/user/account-views.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$guiDir    = ABS_PATH . 'oc-includes/osclass/gui/';
$accountIn = $guiDir . 'account/';
$style     = file_get_contents($guiDir . 'page-style.php');
$style    .= file_get_contents(ABS_PATH . 'oc-includes/assets/osclass/account-layout.css');
$doc       = file_get_contents(ABS_PATH . 'docs/site/developers/account-pages.md');

harness_section('the published class vocabulary');

$partials = glob($accountIn . '*.php');
$partials = array_merge($partials, glob($accountIn . 'parts/*.php'));
$partials[] = $guiDir . 'user-delete_account-content.php';

$emitted = array();
foreach ($partials as $file) {
    $src = file_get_contents($file);

    // Rationale must never reach the browser: an HTML comment renders, a PHP one
    // does not, and the two look alike in a template.
    check('no HTML comment in ' . basename($file), strpos($src, '<!--') === false);

    preg_match_all('/class="([^"]*)"/', $src, $cm);
    foreach ($cm[1] as $attr) {
        $attr = (string) preg_replace('/<\?php.*?\?>/s', ' ', $attr);
        foreach (preg_split('/\s+/', trim($attr)) as $token) {
            if (strpos($token, 'oe-') === 0) {
                $emitted[$token] = true;
            }
        }
    }
}
$emitted = array_keys($emitted);
sort($emitted);
check('the partials emit .oe-* classes at all', $emitted !== array());

foreach ($emitted as $class) {
    check("core styles .{$class}", strpos($style, '.' . $class) !== false);
    check("account-pages.md documents .{$class}", strpos($doc, '`.' . $class . '`') !== false);
}

harness_section('one "You are writing as" line');

$writingAs = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABS_PATH . 'oc-includes/osclass/gui', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (substr($f->getFilename(), -4) === '.php' && strpos((string) file_get_contents($f->getPathname()), 'You are writing as %s') !== false) {
        $writingAs++;
    }
}
check('the "You are writing as" line lives in one file', $writingAs === 1);

harness_section('flash messages');

osc_add_flash_error_message('Went wrong');
osc_add_flash_ok_message('Saved');
osc_add_flash_warning_message('Careful');
$flash = html_of(static fn () => osc_show_flash_message());
preg_match_all('~<div(?: id="flashmessage")? role="([a-z]+)" class="([^"]*)"~', $flash, $boxes, PREG_SET_ORDER);
pin('a flash message carries a role, so it announces without JavaScript', 3, count($boxes));
pin('an error is assertive and everything else is polite', array('alert', 'status', 'status'), array_column($boxes, 1));
pin('the flashmessage-<type> class is still emitted', array('flashmessage flashmessage-error', 'flashmessage flashmessage-ok', 'flashmessage flashmessage-warning'), array_column($boxes, 2));
pin('the dismiss control is still an <a class="ico-close">', 3, preg_match_all('~<a class="btn ico btn-mini ico-close"[^>]*>x</a>~', $flash));
pin('it still carries data-oc-close-label', 3, substr_count($flash, 'ico-close" data-oc-close-label="Dismiss"'));
check('core does not announce the inert control as a button', !str_contains($flash, 'role="button"'));
pin('the flash_js mount is printed once, not once per message', 1, substr_count($flash, '<div id="flash_js"></div>'));

exit(harness_result());

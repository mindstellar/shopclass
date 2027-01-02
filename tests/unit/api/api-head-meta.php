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
 * The API meta tag on public pages: a theme that does not call osc_head() gets it from the `header`
 * hook, a theme may decline it, it carries the page's language, and a page prints it once.
 * Usage: php tests/unit/api/api-head-meta.php
 */

define('OSC_CSRF_SECRET', 'api-head-meta-test-secret');
define('WEB_PATH', 'http://example.test/');

require_once __DIR__ . '/../../lib/api-boot.php';

test_locales(['en_US', 'en_IN']);
osc_set_preference('rewriteEnabled', '1');

$header = static function (): string {
    ob_start();
    osc_run_hook('header');

    return (string) ob_get_clean();
};

osc_add_theme_support('head', ['api' => false]);
check('a theme that declined the api part gets no tag from the hook', !str_contains($header(), 'name="shopclass-api"'));

\mindstellar\theme\ThemeSupports::getInstance()->reset();
$_COOKIE['oc_userLocale'] = 'en_IN';
$out = $header();
check('a theme that does not call osc_head() gets the tag from the header hook', str_contains($out, '<meta name="shopclass-api"'));
check('with a guest token', str_contains($out, '&quot;token&quot;:&quot;scs_'));
check('with the page\'s language, for API calls made from it', str_contains($out, '&quot;locale&quot;:&quot;en_IN&quot;'));
pin('a second header run prints no second tag', '<meta name="generator" content="Shopclass" />', trim($header()));
pin('nor does a theme calling the helper itself', '', osc_api_session_meta());

exit(harness_result());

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
 * Pins the default robots.txt: it disallows the admin path of the install, at the
 * site root or in a subdirectory.
 *
 * Usage: php tests/unit/content/sitemap-robots.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['robots_base'] = 'http://example.com/';
osc_add_filter('base_url', static fn (): string => $GLOBALS['robots_base']);

harness_section('default robots.txt');

$GLOBALS['robots_base'] = 'http://example.com/';
pin(
    'root install',
    "User-agent: *\nDisallow: /oc-admin/\nSitemap: http://example.com/sitemapindex.xml\n",
    Sitemap::defaultRobotsTxt()
);

$GLOBALS['robots_base'] = 'http://example.com/shop/';
pin(
    'subdirectory install',
    "User-agent: *\nDisallow: /shop/oc-admin/\nSitemap: http://example.com/shop/sitemapindex.xml\n",
    Sitemap::defaultRobotsTxt()
);

harness_section('sitemap url');

$GLOBALS['robots_base'] = 'http://example.com/shop/';
pin('index url', 'http://example.com/shop/sitemapindex.xml', osc_sitemap_url());
pin('robots line uses it', 'Sitemap: ' . osc_sitemap_url(), osc_sitemap_robots_line());

exit(harness_result());

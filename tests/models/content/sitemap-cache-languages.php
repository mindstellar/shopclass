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
 * A cached sitemap is kept per language, because its URLs carry the language, and clearing the
 * cache from any language drops every language's copy.
 *
 * Usage:  php tests/models/content/sitemap-cache-languages.php
 *         php tests/run-models.php sitemap-cache-languages
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_sitemap_cache_languages');

seed_locale($admin);
seed_locale($admin, 'es_ES', 'Espanol');
seed_currency($admin);
seed_page($admin, 'about', 'About us');
foreach (array('language' => 'en_US', 'language_prefixes' => '{"es_ES":{"p":"es"}}', 'rewriteEnabled' => '1') as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
osc_invalidate_locale_cache();

$cached = static function (string $code): bool {
    return \mindstellar\language\RequestLocale::run($code, static function (): bool {
        $found = false;
        osc_cache_get('sitemap_page_xml', $found);

        return (bool)$found;
    });
};

harness_section('one copy per language');
test_locale('es_ES');
$spanish = Sitemap::getInstance()->generatePageSitemap(false);
test_locale(null);
$english = Sitemap::getInstance()->generatePageSitemap(false);
check('the Spanish copy links the Spanish home page', str_contains($spanish, '<loc>http://localhost/es/</loc>'), $spanish);
check('the default copy has no prefix', !str_contains($english, '/es/'), $english);
check('both copies are cached', $cached('es_ES') && $cached('en_US'));

harness_section('clearing drops every copy');
osc_sitemap_clear_cache();
check('the default copy is gone', !$cached('en_US'));
check('the Spanish copy is gone', !$cached('es_ES'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

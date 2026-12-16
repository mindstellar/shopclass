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
 * Pins the theme language helpers: osc_home_url() gives the front page in a language and
 * osc_language_field() prints the hidden lang field for any language but the default.
 *
 * DB-free.  Usage:  php tests/unit/language/language-url-helpers.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

osc_set_preference('language', 'en_US');
osc_set_preference('rewriteEnabled', '1');
test_locales(array('en_US', 'es_ES'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'es_ES' => array('p' => 'es', 'old' => array()),
)));

harness_section('osc_home_url()');
pin('the default language has no prefix', 'http://example.com/', osc_home_url());
pin('a named language gets its prefix', 'http://example.com/es/', osc_home_url('es_ES'));
pin('the current language', 'http://example.com/es/', RequestLocale::run('es_ES', static fn (): string => osc_home_url()));

pin(
    'the menu Home item follows the language',
    'http://example.com/es/',
    RequestLocale::run('es_ES', static fn (): string => (string) (\mindstellar\menu\MenuService::coreBuiltin('home')['url'] ?? ''))
);

harness_section('osc_language_field()');
pin('no field for the default language', '', osc_language_field());
pin(
    'the prefix for another language',
    '<input type="hidden" name="lang" value="es" />',
    RequestLocale::run('es_ES', static fn (): string => osc_language_field())
);

exit(harness_result());

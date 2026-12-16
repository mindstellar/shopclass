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
 * A slug equal to a language prefix, live or kept for redirects, is refused, and the message
 * names it. CoreRoutes lists the first path segments the site already answers.
 *
 * DB-free.  Usage:  php tests/unit/language/reserved-prefixes.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\routing\CoreRoutes;
use mindstellar\routing\ReservedSlugs;

osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');
osc_set_preference('rewrite_cat_url', '{CATEGORIES}');
osc_set_preference('rewrite_search_url', 'search');
osc_set_preference('rewrite_contact', 'contact');
osc_set_preference('rewrite_user_login', 'user/login');

harness_section('no prefixes saved');
check('"es" is free', !ReservedSlugs::taken('es'));
pin('no prefixes', array(), ReservedSlugs::languagePrefixes());

harness_section('prefixes saved');
osc_set_preference('language_prefixes', json_encode(array(
    'es_ES' => array('p' => 'es', 'old' => array('sp')),
    'en_GB' => array('p' => 'en-GB'),
)));
pin('live and old prefixes, lowercase', array('es', 'sp', 'en-gb'), ReservedSlugs::languagePrefixes());
foreach (array('es', 'ES', '/sp/', 'en-gb', 'es/guide') as $slug) {
    check('"' . $slug . '" is taken', ReservedSlugs::taken($slug));
}
foreach (array('esp', 'es-guide', 'sports', 'en', '') as $slug) {
    check('"' . $slug . '" is free', !ReservedSlugs::taken($slug));
}
check('"api" still is', ReservedSlugs::taken('api'));
check('the message names the prefix', str_contains(ReservedSlugs::message('/ES/guide'), '"es"'));
check('the api message stays', str_contains(ReservedSlugs::message('api'), '"api"'));
pin('unique() skips a prefix', 'es_1', ReservedSlugs::unique('es', static fn (string $s): bool => false));

harness_section('bad stored value');
osc_set_preference('language_prefixes', 'not json');
pin('ignored', array(), ReservedSlugs::languagePrefixes());

harness_section('first path segments');
$segments = CoreRoutes::firstSegments();
foreach (array('search', 'contact', 'user') as $segment) {
    check('"' . $segment . '" is listed', in_array($segment, $segments, true));
}
check('a placeholder is not a segment', !in_array('{categories}', $segments, true));
check('no admin route', !in_array('oc-admin', $segments, true));
osc_set_preference('rewrite_cat_url', 'shop/{CATEGORIES}');
check('a structure that starts with text is listed', in_array('shop', CoreRoutes::firstSegments(), true));
pin('first segment of the page structure', '{PAGE_SLUG}-p{PAGE_ID}', CoreRoutes::firstSegment('page'));

exit(harness_result());

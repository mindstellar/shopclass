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
 * Pins the language URL prefix rule: the language part when it is unique, the region form when
 * languages share it, stored prefixes kept, renames remembered for redirects, bad values refused.
 *
 * DB-free.  Usage:  php tests/unit/language/language-prefixes.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;

/** Seeds $enabled (the default first) and returns the live prefixes of the others. */
$seeded = static function (array $enabled, ?LanguagePrefixes &$out = null): array {
    $out = new LanguagePrefixes(array(), $enabled[0]);
    $out->seed($enabled);
    $prefixes = array();
    foreach ($enabled as $code) {
        $prefixes[$code] = $out->prefixFor($code);
    }

    return $prefixes;
};

harness_section('the similar-codes table');
pin('en_US*, es_ES', array('en_US' => '', 'es_ES' => 'es'), $seeded(array('en_US', 'es_ES')));
pin('en_US*, en_GB, en_AU, en_IN', array('en_US' => '', 'en_GB' => 'en-gb', 'en_AU' => 'en-au', 'en_IN' => 'en-in'), $seeded(array('en_US', 'en_GB', 'en_AU', 'en_IN')));
pin('es_ES*, en_US, en_GB enabled together', array('es_ES' => '', 'en_US' => 'en-us', 'en_GB' => 'en-gb'), $seeded(array('es_ES', 'en_US', 'en_GB')));
pin('hi_IN*, en_IN', array('hi_IN' => '', 'en_IN' => 'en'), $seeded(array('hi_IN', 'en_IN')));
pin('pt_BR*, pt_PT', array('pt_BR' => '', 'pt_PT' => 'pt-pt'), $seeded(array('pt_BR', 'pt_PT')));
pin('en_US*, pt_PT, pt_BR', array('en_US' => '', 'pt_PT' => 'pt-pt', 'pt_BR' => 'pt-br'), $seeded(array('en_US', 'pt_PT', 'pt_BR'), $pt));
pin('the admin may set br for pt_BR', null, $pt->rename('pt_BR', 'br'));
pin('es_MX*, es_ES, en_US', array('es_MX' => '', 'es_ES' => 'es-es', 'en_US' => 'en'), $seeded(array('es_MX', 'es_ES', 'en_US')));
pin('en_US*, zh_CN, zh_TW', array('en_US' => '', 'zh_CN' => 'zh-cn', 'zh_TW' => 'zh-tw'), $seeded(array('en_US', 'zh_CN', 'zh_TW'), $zh));
pin('the admin may set zh-hant for zh_TW', null, $zh->rename('zh_TW', 'zh-hant'));
pin('a bare code is used as it is', array('en_US' => '', 'ar' => 'ar'), $seeded(array('en_US', 'ar')));

harness_section('a later-enabled sibling');
$seeded(array('es_ES', 'en_US'), $later);
$later->assign('en_GB', array('es_ES', 'en_US', 'en_GB'));
pin('en_US keeps en, en_GB gets the region form', array('en', 'en-gb'), array($later->prefixFor('en_US'), $later->prefixFor('en_GB')));
pin('seeding again changes nothing', $later->all(), (function () use ($later) {
    $later->seed(array('es_ES', 'en_US', 'en_GB'));

    return $later->all();
})());

harness_section('collisions');
$taken = new LanguagePrefixes(array('fr_FR' => array('p' => 'es')), 'en_US');
pin('a taken language part gets the region', 'es-es', $taken->assign('es_ES', array('en_US', 'fr_FR', 'es_ES')));
$both = new LanguagePrefixes(array('fr_FR' => array('p' => 'es'), 'de_DE' => array('p' => 'es-es')), 'en_US');
pin('a taken region form gets a number', 'es-es2', $both->assign('es_ES', array('en_US', 'fr_FR', 'de_DE', 'es_ES')));
$bare = new LanguagePrefixes(array('fr_FR' => array('p' => 'ar')), 'en_US');
pin('a taken bare code gets a number', 'ar-02', $bare->assign('ar', array('en_US', 'fr_FR', 'ar')));
$oldTaken = new LanguagePrefixes(array('fr_FR' => array('p' => 'fr', 'old' => array('es'))), 'en_US');
pin('another language\'s old prefix counts as taken', 'es-es', $oldTaken->assign('es_ES', array('en_US', 'fr_FR', 'es_ES')));
$clashing = new LanguagePrefixes(array(), 'en_US', static fn (string $p): ?string => $p === 'de' ? 'category' : null);
pin('a prefix the slug checker refuses is skipped', 'de-de', $clashing->assign('de_DE', array('en_US', 'de_DE')));
$full = new LanguagePrefixes(array('es_ES' => array('p' => 'es')), 'en_US', static fn (string $p): ?string => 'route');
$full->seed(array('en_US', 'de_DE', 'es_ES'));
pin('a language no prefix can be made for is left out, the rest kept', array('es_ES' => array('p' => 'es', 'old' => array())), $full->all());

harness_section('a rename keeps the old prefix');
$seeded(array('en_US', 'es_ES', 'fr_FR'), $renamed);
pin('es_ES can become sp', null, $renamed->rename('es_ES', 'sp'));
pin('the new prefix is live', array('sp', 'es_ES'), array($renamed->prefixFor('es_ES'), $renamed->codeFor('sp')));
pin('the old one is remembered for redirects', array(null, 'es_ES'), array($renamed->codeFor('es'), $renamed->formerCodeFor('es')));
check('another language cannot take the old prefix', $renamed->rename('fr_FR', 'es') !== null);
pin('renaming back is allowed and clears it from the old list', array(null, array('p' => 'es', 'old' => array('sp'))), array($renamed->rename('es_ES', 'es'), $renamed->all()['es_ES']));

harness_section('refused values');
$checked = new LanguagePrefixes(
    array('es_ES' => array('p' => 'es'), 'fr_FR' => array('p' => 'fr', 'old' => array('fra'))),
    'en_US',
    static fn (string $p): ?string => $p === 'car' ? 'category' : null
);
foreach (array(
    'uppercase'                     => 'Es',
    'one letter'                    => 'e',
    'an underscore code'            => 'es_es',
    'two dashes'                    => 'es-es-x',
    'longer than 12'                => 'esp-abcdefghi',
    'empty'                         => '',
    'a fixed name'                  => 'api',
    'a slug the checker refuses'    => 'car',
    'a live prefix of another'      => 'fr',
    'an old prefix of another'      => 'fra',
) as $label => $value) {
    check("$label ($value) is refused", $checked->invalid('es_ES', $value) !== null);
}
check('the default language takes no prefix', $checked->invalid('en_US', 'en') !== null);
pin('a refused rename changes nothing', 'es', ($checked->rename('es_ES', 'fr') !== null) ? $checked->prefixFor('es_ES') : 'changed');
pin('its own prefix stays valid', null, $checked->invalid('es_ES', 'es'));
pin('a clash names what it clashes with', '"car" is already a category. Choose another prefix.', $checked->invalid('es_ES', 'car'));

harness_section('a default change');
$seeded(array('en_US', 'es_ES'), $swap);
$swap->setDefault('es_ES', array('en_US', 'es_ES'));
pin('the new default has no prefix; its old one redirects', array('', null, 'es_ES'), array($swap->prefixFor('es_ES'), $swap->codeFor('es'), $swap->formerCodeFor('es')));
pin('the former default gets a generated prefix', 'en', $swap->prefixFor('en_US'));

harness_section('the stored map');
osc_set_preference(LanguagePrefixes::PREFERENCE, '{"es_ES":{"p":"es","old":["sp",3]},"bad":"x","de_DE":{"old":["de"]}}');
osc_set_preference('language', 'en_US');
$loaded = LanguagePrefixes::load();
pin('bad entries are dropped on load', array('es_ES' => array('p' => 'es', 'old' => array('sp')), 'de_DE' => array('p' => '', 'old' => array('de'))), $loaded->all());
pin('a language with no stored prefix has none', null, $loaded->prefixFor('de_DE'));
$loaded->rename('es_ES', 'esp');
$loaded->save();
pin('save then load round-trips', $loaded->all(), LanguagePrefixes::load()->all());
pin('an empty map is stored as a JSON object', '{}', (new LanguagePrefixes(array(), 'en_US'))->toJson());

harness_section('root URLs');
pin('friendly URLs on', 'https://x.test/esp/', $loaded->root('es_ES', 'https://x.test/', true));
pin('friendly URLs off', 'https://x.test/?lang=esp', $loaded->root('es_ES', 'https://x.test/', false));
pin('the default language is the base URL', 'https://x.test/', $loaded->root('en_US', 'https://x.test/', true));
pin('a language with no prefix yet is the base URL', 'https://x.test/', $loaded->root('de_DE', 'https://x.test/', false));

exit(harness_result());

/* file end: ./tests/unit/language/language-prefixes.php */

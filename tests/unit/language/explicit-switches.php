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
 * Translation::inLocale() switches the request language too, so URLs built inside it carry that
 * language, and puts it back afterwards, also on an exception. The old setter switches the
 * request without touching $_COOKIE.
 *
 * DB-free.  Usage:  php tests/unit/language/explicit-switches.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;

osc_set_preference('language', 'en_US');
osc_set_preference('rewriteEnabled', '1');
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'en_US' => array('p' => '', 'old' => array()),
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array()),
)));
$_COOKIE = array();
test_locale(null);
Translation::init();

$root = static fn (): string => LanguagePrefixes::load()->root();

harness_section('inLocale switches the URLs as well as the texts');
$inside = Translation::inLocale('es_ES', static fn (): array => array(osc_current_user_locale(), $root()));
pin('a URL built inside carries the language', array('es_ES', 'http://example.com/es/'), $inside);
pin('...and the request language is back after', array('en_US', 'http://example.com/'), array(osc_current_user_locale(), $root()));

try {
    Translation::inLocale('es_ES', static function (): void {
        throw new RuntimeException('Failed in ' . osc_current_user_locale());
    });
} catch (RuntimeException $e) {
    pin('the callback runs in the language and its error reaches the caller', 'Failed in es_ES', $e->getMessage());
}
pin('a failed callback restores the request language', 'en_US', osc_current_user_locale());

$nested = Translation::inLocale('es_ES', static fn (): array => array(
    Translation::inLocale('en_GB', static fn (): string => $root()),
    $root(),
));
pin('a nested switch restores the outer language', array('http://example.com/en-gb/', 'http://example.com/es/'), $nested);

harness_section('inLocale in the language the texts already use');
// The texts are English, but the request is Spanish: a mail for an English user still needs English links.
test_locale('es_ES');
$same = Translation::inLocale('en_US', static fn (): array => array(osc_current_user_locale(), $root()));
pin('the request language follows the switch', array('en_US', 'http://example.com/'), $same);
pin('...and returns to the request language', 'es_ES', osc_current_user_locale());
try {
    Translation::inLocale('en_US', static function (): void {
        throw new RuntimeException('Failed in ' . osc_current_user_locale());
    });
} catch (RuntimeException $e) {
    pin('a failing callback also runs in the language', 'Failed in en_US', $e->getMessage());
}
pin('...and the request language comes back', 'es_ES', osc_current_user_locale());
test_locale(null);

harness_section('the old setter');
osc_set_current_user_locale('es_ES');
pin('it switches the rest of the request', 'es_ES', osc_current_user_locale());
pin('it leaves $_COOKIE alone', array(), $_COOKIE);
osc_set_current_user_locale('xx_XX');
pin('an unknown language is ignored', 'es_ES', osc_current_user_locale());
test_locale(null);

exit(harness_result());

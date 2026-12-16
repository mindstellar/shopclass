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
 * A core form printed in a language posts that language back: the hidden `lang` field carries
 * the prefix, and the POST that follows is in the same language, so its flash text and
 * redirect URLs stay in it. The default language prints no field.
 *
 * DB-free.  Usage:  php tests/unit/language/form-language-field.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

foreach (array('rewriteEnabled' => '1', 'language' => 'en_US', 'rewrite_contact' => 'contact') as $name => $value) {
    osc_set_preference($name, $value);
}
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'en_US' => array('p' => '', 'old' => array()),
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array()),
)));
unset($_COOKIE['oc_userLocale']);

/** Starts a request: GET or POST with these fields, resolved as oc-load.php does. */
function form_language_request(string $method, string $uri, array $post = array()): void
{
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $get);
    $_GET                      = $get;
    $_POST                     = $post;
    $_SERVER['REQUEST_URI']    = REL_WEB_URL . $uri;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_REFERER']   = '';
    RequestLocale::init();
}

/** The `lang` value of the first hidden lang input in $html, or null. */
function form_language_value(string $html): ?string
{
    return preg_match('/<input type="hidden" name="lang" value="([^"]*)"/', $html, $m) === 1 ? $m[1] : null;
}

harness_section('the field carries the page language');
form_language_request('GET', 'es/contact');
pin('a Spanish page prints the es prefix', 'es', form_language_value(RequestLocale::formField()));
form_language_request('GET', 'en-gb/contact');
pin('a region prefix is printed whole', 'en-gb', form_language_value(RequestLocale::formField()));
form_language_request('GET', 'contact');
pin('the default language prints no field', '', RequestLocale::formField());
form_language_request('GET', 'index.php?page=contact&lang=es');
pin('?lang=es prints the field too', 'es', form_language_value(RequestLocale::formField()));

harness_section('the listing form and the form builder include it');
form_language_request('GET', 'es/post');
ob_start();
ItemForm::route_hidden();
pin('the publish form has the field', 'es', form_language_value((string) ob_get_clean()));

harness_section('the POST comes back in the same language');
form_language_request('GET', 'es/contact');
$field = form_language_value(RequestLocale::formField());
form_language_request('POST', 'index.php', array('page' => 'contact', 'lang' => $field));
pin('the posted request is Spanish', 'es_ES', osc_current_user_locale());
pin('the redirect URL it builds has /es/', true, str_contains(osc_contact_url(), '/es/'));
form_language_request('POST', 'index.php', array('page' => 'contact', 'lang' => 'zz'));
pin('an unknown posted language is the default', 'en_US', osc_current_user_locale());
form_language_request('POST', 'index.php', array('page' => 'contact', 'lang' => array('es')));
pin('an array in the field is ignored', 'en_US', osc_current_user_locale());

harness_section('the admin never prints it');
pin('no field under OC_ADMIN', '', (function (): string {
    $child = tempnam(sys_get_temp_dir(), 'fl');
    file_put_contents($child, '<?php define("OC_ADMIN", true); define("WEB_PATH", "http://example.com/"); require ' . var_export(dirname(__DIR__, 2) . '/lib/boot.php', true) . ';'
        . ' test_locales(["en_US", "es_ES"]); osc_set_preference("language", "en_US");'
        . ' osc_set_preference("language_prefixes", \'{"es_ES":{"p":"es"}}\');'
        . ' \mindstellar\language\RequestLocale::set("es_ES"); echo \mindstellar\language\RequestLocale::formField();');
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child));
    unlink($child);

    return $out;
})());

exit(harness_result());

/* file end: ./tests/unit/language/form-language-field.php */

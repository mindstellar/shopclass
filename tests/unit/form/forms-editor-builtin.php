<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The built-in field editor and the form editor: sections and their order, one input per
 * enabled language, the fold value, escaping, and that any registered form gets the same editor.
 *
 * Usage:  php tests/unit/form/forms-editor-builtin.php
 */

declare(strict_types=1);

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}
if (!defined('OC_ADMIN')) {
    define('OC_ADMIN', true);
}

require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once __DIR__ . '/../../lib/admin-ui-stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';

use mindstellar\form\FormRegistry;

$GLOBALS['view'] = array();
$GLOBALS['prefs'] = array();
function __get($key)
{
    return $GLOBALS['view'][$key] ?? null;
}
function osc_get_preference($key)
{
    return $GLOBALS['prefs'][$key] ?? '';
}
function osc_language()
{
    return 'en_US';
}
function osc_current_admin_locale()
{
    return 'en_US';
}
function osc_get_locales()
{
    return array(array('pk_c_code' => 'fr_FR', 's_name' => 'French'), array('pk_c_code' => 'en_US', 's_name' => 'English'));
}

$spec = array(
    'title'  => 'Contact <form>',
    'groups' => array('main' => 'Main'),
    'fields' => array(
        array('name' => 'message', 'label' => 'Message', 'group' => 'main', 'words' => array('label', 'help'), 'modes' => array('required', 'optional', 'off'), 'default' => 'optional'),
        array('name' => 'email', 'label' => 'E-mail', 'group' => 'main', 'words' => array('label'), 'modes' => array('required'), 'default' => 'required', 'levels' => array('a' => 'Level A', 'b' => 'Level B')),
    ),
);
FormRegistry::getInstance()->register('contact', $spec);

$draw = static function (string $form, string $name, string $json = '') {
    $GLOBALS['prefs']        = $json === '' ? array() : array('form_' . $form => $json);
    $store                   = new \mindstellar\form\FormSettings();
    $GLOBALS['view']         = array(
        'builtin_id'    => $form,
        'builtin_field' => FormRegistry::getInstance()->field($form, $name),
        'builtin_saved' => $store->saved($form, $name),
        'builtin_rules' => $store->rules($form, $name),
    );
    ob_start();
    require ABS_PATH . 'oc-admin/themes/modern/fields/builtin_field.php';

    return (string) ob_get_clean();
};

$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

    return new DOMXPath($doc);
};
$texts = static fn (DOMXPath $x, string $q): array => array_map(static fn ($n): string => trim($n->textContent), iterator_to_array($x->query($q)));
$value = static fn (DOMXPath $x, string $q): ?string => $x->query($q)->item(0)?->attributes?->getNamedItem('value')?->nodeValue;

harness_section('built-in editor');
$saved = (string) json_encode(array('v' => 1, 'fields' => array('message' => array('mode' => 'required', 'width' => 'half', 'class' => 'wide', 'locale' => array(
    'en_US' => array('label' => 'Your <b>note</b>', 'help' => 'Say hi'),
)))));
$html = $draw('contact', 'message', $saved);
$x    = $dom($html);

pin('sections come in the order Basics, Words posters see, Layout and code', array('Basics', 'Words posters see', 'Layout and code'), $texts($x, '//h3[@class="fb-sec-title"] | //details/summary/b'));
pin('Show this field is the first thing in Basics', 'Show this field', $texts($x, '//section[1]/div[@class="fb-field"][1]/label')[0] ?? null);
pin('title is the saved label, as text', 'Your <b>note</b>', $texts($x, '//h2')[0] ?? null);
pin('sub line names the form from its registered title', 'Built-in field · Contact <form>', $texts($x, '//div[@class="fb-pane-title"]/p')[0] ?? null);
pin('the field\'s modes are radios, the saved one checked', array(array('required', 'optional', 'off'), 'required'), array(
    array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($x->query('//input[@name="mode"]'))), $value($x, '//input[@name="mode"][@checked]'),
));
pin('only the declared words, once per enabled language', array('words[en_US][label]', 'words[en_US][help]', 'words[fr_FR][label]', 'words[fr_FR][help]'), array_map(
    static fn ($n) => $n->getAttribute('name'),
    iterator_to_array($x->query('//input[starts-with(@name,"words[")]'))
));
pin('the site language is shown, the others hidden but still in the form', array(false, true), array(
    $x->query('//*[@data-fb-locale="en_US"]')->item(0)?->hasAttribute('hidden'), $x->query('//*[@data-fb-locale="fr_FR"]')->item(0)?->hasAttribute('hidden'),
));
pin('the saved words fill the boxes', array('Your <b>note</b>', 'Say hi'), array($value($x, '//input[@name="words[en_US][label]"]'), $value($x, '//input[@name="words[en_US][help]"]')));
pin('the language picker sits in the words heading', 1, $x->query('//section[2]/div[@class="fb-sec-head"]/label/select[@data-fb-lang]')->length);
pin('the fold value is the saved width and class', 'Half width · wide', $texts($x, '//span[@class="fb-fold-value"]')[0] ?? null);
pin('width and class hold the saved values', array('half', 'wide'), array($value($x, '//input[@name="width"][@checked]'), $value($x, '//input[@name="class"]')));
pin('no inline script', 0, $x->query('//script')->length);

$x = $dom($draw('contact', 'message'));
pin('fold value with nothing saved', 'Auto width · no CSS class', $texts($x, '//span[@class="fb-fold-value"]')[0] ?? null);

harness_section('field with one mode and a level');
$x = $dom($draw('contact', 'email'));
pin('one mode: no radios', 0, $x->query('//input[@name="mode"]')->length);
pin('the level select is in a Required-only wrapper, with the saved level', 'b', $value($x, '//*[@data-fb-when="required"]//select[@name="level"]/option[@selected]'));

harness_section('form editor');
$GLOBALS['view'] = array(
    'group'      => array('pk_i_id' => 5, 's_name' => 'Jobs "x"', 's_slug' => 'jobs', 's_meta' => '{"placeable":1}'),
    'categories' => array(),
    'selected'   => array(),
);
ob_start();
require ABS_PATH . 'oc-admin/themes/modern/fields/group_iframe.php';
$x = $dom((string) ob_get_clean());
foreach (array('page' => 'ajax', 'action' => 'group_post', 'id' => '5', 'group_name' => 'Jobs "x"', 'group_slug' => 'jobs') as $k => $v) {
    pin('posts ' . $k, $v, $value($x, '//form//input[@name="' . $k . '"]'));
}
pin('the block box is ticked', 1, $x->query('//input[@name="group_placeable"][@checked]')->length);
pin('Identifier sits in the Layout and code fold', 1, $x->query('//details[@class="fb-fold"]//input[@name="group_slug"]')->length);
pin('Delete form sits in the danger zone', '5', $x->query('//div[@class="fb-danger"]/button')->item(0)?->getAttribute('data-fb-delete-form'));
pin('no inline script', 0, $x->query('//script')->length);

harness_section('icons, tabs and the shared-field note');
$x = $dom($html);
pin('the built-in editor shows each mode with its icon', array('bi-circle-fill', 'bi-circle', 'bi-eye-slash'), array_map(
    static fn ($n) => preg_replace('/^bi /', '', (string) $n->getAttribute('class')),
    iterator_to_array($x->query('//div[@role="radiogroup"][@aria-label="Show this field"]//label/i'))
));
pin('every editor has the Edit and Preview tabs after its head', array('Edit', 'Preview'), $texts($x, '//div[@class="fb-pane-tabs"]/button'));
$drawField = static function (int $formCount) use ($dom): DOMXPath {
    $field = array('pk_i_id' => 7, 's_name' => 'Colour', 'e_type' => 'TEXT', 'b_required' => 1, 'b_searchable' => 0, 's_slug' => 'colour', 's_options' => '', 's_meta' => '',
        'locale' => array('en_US' => array('s_name' => 'Colour')), 'width' => '', 'class' => '', 'rules' => array());
    $GLOBALS['view'] = array('field' => $field, 'allFields' => array($field), 'form' => array('pk_i_id' => 3, 's_name' => 'Jobs'), 'form_count' => $formCount);
    ob_start();
    require ABS_PATH . 'oc-admin/themes/modern/fields/iframe.php';

    return $dom((string) ob_get_clean());
};
foreach (array(0 => 0, 1 => 1, 2 => 1) as $count => $notes) {
    pin('a field in ' . $count . ' forms prints ' . $notes . ' shared-field note', $notes, $drawField($count)->query('//p[@class="fb-note"][i[contains(@class,"bi-info-circle")]]')->length);
}
$custom = $drawField(1);
pin('the custom editor shows Required and Optional with their icons', array('bi-circle-fill', 'bi-circle'), array_map(
    static fn ($n) => preg_replace('/^bi /', '', (string) $n->getAttribute('class')),
    iterator_to_array($custom->query('//div[@role="radiogroup"][@aria-label="Show this field"]//label/i'))
));
pin('the custom editor has the same tabs', array('Edit', 'Preview'), $texts($custom, '//div[@class="fb-pane-tabs"]/button'));

exit(harness_result());

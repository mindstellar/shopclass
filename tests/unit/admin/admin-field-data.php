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
 * Pins Field::data(), the field data an admin theme's form parts draw from.
 *
 * A theme prints only what this hands it, so each rule core owns must already be applied:
 * when 'required' reaches the control, when maxlength is honest, that a saved secret never
 * travels, option order and selection, radio ids, locale order and the open tab, and that
 * a custom field's callback runs once. The data must agree with what Field draws today.
 *
 * DB-free: the languages are in memory.
 *
 * Usage: php tests/unit/admin/admin-field-data.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\ui\Field;

test_locales(array(
    'en_US',
    array('pk_c_code' => 'es_ES', 's_name' => 'Español'),
    array('pk_c_code' => 'fr_FR', 's_name' => 'Français'),
));

/** The site's default language, and the signed-in admin's own. */
function speaks(string $site, string $admin): void
{
    osc_set_preference('language', $site);
    Session::getInstance()->_setEphemeral('adminLocale', $admin);
}

/** @return array<string,mixed> */
function field_data(array $spec, bool $capture = false): array
{
    return (new Field($spec))->data($capture);
}

speaks('en_US', 'en_US');

harness_section('key sets per kind');
$common = array(
    'kind', 'name', 'id', 'label', 'label_html', 'row_label', 'label_for', 'layout', 'row', 'required',
    'required_attr', 'disabled', 'attrs', 'describedby', 'placeholder', 'maxlength', 'error', 'error_id',
    'help', 'help_html', 'help_id', 'help_tone', 'prefix', 'suffix', 'width', 'class', 'monospace',
    'depends', 'depends_json',
);
$extra = array(
    'text'           => array('input_type', 'value'),
    'email'          => array('input_type', 'value'),
    'url'            => array('input_type', 'value'),
    'tel'            => array('input_type', 'value'),
    'number'         => array('value', 'min', 'max', 'step'),
    'color'          => array('value'),
    'hidden'         => array('value'),
    'textarea'       => array('value', 'rows'),
    'richtext'       => array('value', 'rows', 'editor_config'),
    'secret'         => array('saved', 'reveal', 'show_label', 'hide_label', 'removable', 'remove_name', 'remove_id', 'remove_label', 'remove_note'),
    'select'         => array('value', 'options'),
    'radio'          => array('value', 'options'),
    'checkbox'       => array('checked', 'value'),
    'image'          => array('value', 'preview_url', 'kept', 'remove_name', 'remove_id', 'accept', 'choose_label', 'remove_label'),
    'category_modes' => array('html'),
    'custom'         => array('html'),
);
$kinds = array_keys($extra);
sort($kinds);
$declared = array_keys(\mindstellar\admin\FormParts::KINDS);
sort($declared);
pin('every kind has an entry', $declared, $kinds);
foreach ($extra as $kind => $keys) {
    $want = array_merge($common, $keys);
    $got  = array_keys(field_data(array('type' => $kind, 'name' => 'f_' . $kind, 'value' => 'x')));
    sort($want);
    sort($got);
    pin("$kind has exactly its keys", $want, $got);
}
$text = field_data(array('type' => 'url', 'name' => 'u', 'value' => 'http://x'));
pin('email/url/tel keep their input type', 'url', $text['input_type']);
pin('a type nobody declared is drawn as text', array('text', 'text'), array(
    field_data(array('type' => 'weird', 'name' => 'w'))['kind'],
    field_data(array('type' => 'weird', 'name' => 'w'))['input_type'],
));
pin('the id is derived from the name', 'field-site_title', field_data(array('name' => 'site_title'))['id']);

harness_section('required on the control');
$req = static fn (array $spec): bool => field_data($spec + array('name' => 'r', 'required' => true))['required_attr'];
check('a text field carries it', $req(array('type' => 'text')));
check('a hidden field never does', !$req(array('type' => 'hidden')));
check('a dependent field without its own row never does', !$req(array('type' => 'text', 'depends' => 'm', 'row' => false)));
check('a dependent field with its row does', $req(array('type' => 'text', 'depends' => 'm')));
check('a stored image never does', !$req(array('type' => 'image', 'value' => '12')));
check('an empty image does', $req(array('type' => 'image', 'value' => '')));
check('richtext never does', !$req(array('type' => 'richtext')));
check('the label still says required', field_data(array('type' => 'richtext', 'name' => 'r', 'required' => true))['required']);

harness_section('maxlength');
$max = static fn (array $spec): ?int => field_data($spec + array('name' => 'm', 'maxlength' => 20))['maxlength'];
pin('a purified text field drops it', null, $max(array('type' => 'text')));
pin('a text field with purify off keeps it', 20, $max(array('type' => 'text', 'purify' => false)));
pin('an email field keeps it', 20, $max(array('type' => 'email')));
pin('a number field drops it', null, $max(array('type' => 'number')));
$dup = field_data(array('type' => 'email', 'name' => 'm', 'maxlength' => 20, 'attrs' => array('maxlength' => 5, 'readonly' => true)));
pin('the attrs copy goes when maxlength is declared', array('readonly' => true), $dup['attrs']);

harness_section('secret');
$saved = field_data(array('type' => 'secret', 'name' => 's', 'stored' => true, 'placeholder' => 'Key'));
pin('a saved secret has no placeholder', null, $saved['placeholder']);
check('and says it is saved', $saved['saved'] === true);
check('and has no value key', !array_key_exists('value', $saved));
$typed = field_data(array('type' => 'secret', 'name' => 's', 'value' => 'hunter2', 'placeholder' => 'Key'));
check('a secret with a value counts as saved, and the value is not sent', $typed['saved'] && !in_array('hunter2', $typed, true));
$empty = field_data(array('type' => 'secret', 'name' => 's', 'placeholder' => 'Key', 'reveal' => true));
pin('an empty secret keeps its placeholder', 'Key', $empty['placeholder']);
check('and its reveal flag', $empty['reveal'] && $empty['show_label'] !== '' && $empty['hide_label'] !== '');

harness_section('select');
$select = field_data(array(
    'type'        => 'select',
    'name'        => 'sel',
    'value'       => 'c',
    'placeholder' => 'Pick one',
    'options'     => array('a' => 'A', 'Group' => array('b' => 'B', 'c' => 'C'), 'd' => 'D'),
));
pin('options keep their order, groups nested', array(
    array('value' => 'a', 'label' => 'A', 'selected' => false),
    array('group' => 'Group', 'options' => array(
        array('value' => 'b', 'label' => 'B', 'selected' => false),
        array('value' => 'c', 'label' => 'C', 'selected' => true),
    )),
    array('value' => 'd', 'label' => 'D', 'selected' => false),
), $select['options']);
pin('the placeholder is the empty first option', 'Pick one', $select['placeholder']);

harness_section('radio');
$radio = field_data(array(
    'type'    => 'radio',
    'name'    => 'rad',
    'label'   => 'Pick',
    'value'   => 'y',
    'options' => array('x' => 'X', 'y' => array('label' => 'Y', 'id' => 'own-id', 'custom_html' => '<b>c</b>'), 'z' => array('label' => 'Z', 'disabled' => true)),
));
pin('ids count the options and honour an option id', array('field-rad-1', 'own-id', 'field-rad-3'), array_column($radio['options'], 'id'));
pin('the stored value is checked', array(false, true, false), array_column($radio['options'], 'checked'));
pin('a disabled option says so', array(false, false, true), array_column($radio['options'], 'disabled'));
pin('custom markup rides along', '<b>c</b>', $radio['options'][1]['custom_html']);
pin('the row label points at nothing', '', $radio['label_for']);

harness_section('errors, hints and describedby');
$err = field_data(array(
    'type'  => 'text',
    'name'  => 'e',
    'error' => 'Too long',
    'help'  => 'A hint',
    'attrs' => array('aria-describedby' => 'own-a  own-b'),
));
pin('the error id', 'field-e-error', $err['error_id']);
pin('the hint id', 'field-e-help', $err['help_id']);
pin('the declared describedby ids, split', array('own-a', 'own-b'), $err['describedby']);
pin('and kept in attrs', 'own-a  own-b', $err['attrs']['aria-describedby']);
$quiet = field_data(array('type' => 'text', 'name' => 'q'));
pin('no error, no hint: no ids', array('', '', array()), array($quiet['error_id'], $quiet['help_id'], $quiet['describedby']));
$closure = field_data(array('type' => 'text', 'name' => 'q', 'help_html' => static fn () => '<b>late</b>', 'help_tone' => 'warning'));
pin('a help_html closure is resolved', '<b>late</b>', $closure['help_html']);
pin('a warning hint keeps its tone', 'warning', $closure['help_tone']);

harness_section('depends');
$dep = field_data(array('type' => 'text', 'name' => 'd', 'depends' => 'master', 'depends_value' => array('a&b', 2)));
pin('depends names the master', 'master', $dep['depends']);
pin('depends_json decodes to the declared list', array('a&b', '2'), json_decode($dep['depends_json'], true));
check('with no & left for the escaper', strpos($dep['depends_json'], '&') === false, $dep['depends_json']);
pin('no depends, no JSON', '', field_data(array('type' => 'text', 'name' => 'd'))['depends_json']);

harness_section('layout, row and labels');
pin('hidden draws no row', false, field_data(array('type' => 'hidden', 'name' => 'h'))['row']);
pin('stacked draws no row', array('stacked', false), array_values(array_intersect_key(
    field_data(array('type' => 'text', 'name' => 's', 'layout' => 'stacked')),
    array('layout' => 1, 'row' => 1)
)));
$box = field_data(array('type' => 'checkbox', 'name' => 'c', 'label' => 'Enable', 'checked' => true));
pin('a checkbox row label defaults to empty', '', $box['row_label']);
pin('a checkbox is checked and posts 1', array(true, '1'), array($box['checked'], $box['value']));
pin('row_label replaces the row text elsewhere', 'Row', field_data(array('name' => 'x', 'label' => 'L', 'row_label' => 'Row'))['row_label']);
pin('an unknown width draws as full', 'full', field_data(array('name' => 'x', 'width' => 'odd'))['width']);
pin('custom with an id labels it', 'cid', field_data(array('type' => 'custom', 'name' => 'x', 'id' => 'cid'))['label_for']);

harness_section('image');
$img = field_data(array('type' => 'image', 'name' => 'logo', 'value' => '7', 'preview_url' => 'http://x/7.png'));
pin('a stored image', array('7', true, 'logo_remove', 'field-logo-remove', 'image/*'), array(
    $img['value'], $img['kept'], $img['remove_name'], $img['remove_id'], $img['accept'],
));

harness_section('translated fields');
$spec = array(
    'type'           => 'text',
    'name'           => 'title',
    'label'          => 'Title',
    'translate'      => true,
    'required'       => true,
    'translate_name' => '%s#s_title',
    'locales'        => array('en_US' => 'English', 'es_ES' => 'Español', 'fr_FR' => 'Français'),
    'value'          => array('en_US' => 'Hello', 'fr_FR' => 'Bonjour'),
    'error'          => array('fr_FR' => 'Too long'),
    'locale_notes'   => array('es_ES' => '<p>note</p>'),
);
speaks('es_ES', 'fr_FR');
$tr = field_data($spec);
pin('site default first', array('es_ES', 'en_US', 'fr_FR'), array_column($tr['locales'], 'code'));
pin('opens on the site default', array(true, false, false), array_column($tr['locales'], 'open'));
pin('marks the admin language', array(false, false, true), array_column($tr['locales'], 'mine'));
pin('per-locale names via translate_name', array('es_ES#s_title', 'en_US#s_title', 'fr_FR#s_title'), array_map(
    static fn (array $l): string => $l['control']['name'],
    $tr['locales']
));
pin('per-locale errors', array('', '', 'Too long'), array_column($tr['locales'], 'error'));
pin('the locale control carries its error and its id', array('Too long', 'field-fr_FR-s_title-error'), array(
    $tr['locales'][2]['control']['error'],
    $tr['locales'][2]['control']['error_id'],
));
pin('only the open locale is required of the browser', array(true, false, false), array_map(
    static fn (array $l): bool => $l['control']['required_attr'],
    $tr['locales']
));
pin('each locale still marks the label required', array(true, true, true), array_map(
    static fn (array $l): bool => $l['control']['required'],
    $tr['locales']
));
pin('values by locale, in locale order', array('es_ES' => '', 'en_US' => 'Hello', 'fr_FR' => 'Bonjour'), $tr['value']);
pin('panel ids', 'field-title-fr_FR', $tr['locales'][2]['panel_id']);
pin('notes ride along', '<p>note</p>', $tr['locales'][0]['note_html']);
pin('the aria-label names the locale', 'Title (Español)', $tr['locales'][0]['control']['attrs']['aria-label']);
check('three locales draw tabs and a strip', $tr['tabs'] && $tr['strip']);
pin('tabs => false drops the strip only', array(true, false), array_values(array_intersect_key(
    field_data(array('tabs' => false) + $spec),
    array('tabs' => 1, 'strip' => 1)
)));
pin('the top-level error is empty when errors are per locale', '', $tr['error']);

speaks('es_ES', 'fr_FR');
pin('opens on the admin language when the field does not offer the site default', array(false, true), array_column(
    field_data(array('locales' => array('en_US' => 'English', 'fr_FR' => 'Français')) + $spec)['locales'],
    'open'
));
speaks('en_US', 'en_US');

// Each piece must agree with what osc_admin_field() draws for the same spec.
speaks('es_ES', 'fr_FR');
ob_start();
osc_admin_field($spec);
$html = (string)ob_get_clean();
check('the row label points where the drawn label points', strpos($html, 'for="' . $tr['label_for'] . '"') !== false, $html);
foreach ($tr['locales'] as $locale) {
    $control = $locale['control'];
    check($locale['code'] . ': drawn with its id and name', strpos(
        $html,
        'id="' . $control['id'] . '" name="' . $control['name'] . '"'
    ) !== false, $html);
}
check('the open locale is the active tab', strpos($html, 'class="ui-tabs-active ui-state-active"><a href="#field-title-es_ES"') !== false, $html);
speaks('en_US', 'en_US');

harness_section('custom and category_modes html');
$calls  = 0;
$custom = array(
    'type'   => 'custom',
    'name'   => 'cust',
    'render' => static function (array $s) use (&$calls) {
        $calls++;
        echo '<span data-x="' . osc_esc_html($s['name']) . '">custom</span>';
    },
);
pin('without capture the callback does not run', array('', 0), array(field_data($custom)['html'], $calls));
$captured = field_data($custom, true);
pin('html equals the callback output', '<span data-x="cust">custom</span>', $captured['html']);
pin('and the callback ran once', 1, $calls);

$level  = ob_get_level();
$threw  = false;
try {
    field_data(array('type' => 'custom', 'name' => 'boom', 'render' => static function () {
        echo 'half';
        throw new RuntimeException('boom');
    }), true);
} catch (RuntimeException $e) {
    $threw = true;
}
check('a throwing callback throws through', $threw);
pin('and leaves no open buffer', $level, ob_get_level());

exit(harness_result());

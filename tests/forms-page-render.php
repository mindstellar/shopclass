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
 * The Forms > Manage forms page, rendered by the real template: one built-in card per registered form,
 * one row look for built-in and custom fields, quiet empty line, summary counts, escaped names.
 *
 * DB-free.  Usage: php tests/forms-page-render.php
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
if (!defined('OC_ADMIN')) {
    define('OC_ADMIN', true);
}

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once __DIR__ . '/lib/stubs.php';
require_once __DIR__ . '/lib/admin-ui-stubs.php';

$GLOBALS['prefs'] = array();
$GLOBALS['view']  = array();

foreach (array(
    '__get'                          => '$k',
    'osc_get_preference'             => '$k, $s = ""',
    'osc_language'                   => '',
    'osc_current_admin_locale'       => '',
    'osc_csrf_token_url'             => '',
    'osc_enqueue_script'             => '...$a',
    'osc_register_script'            => '...$a',
    'osc_asset_url_versioned'        => '$u',
    'osc_current_admin_theme_js_url' => '$f',
    'osc_admin_page'                 => '...$a',
    'osc_current_admin_theme_path'   => '...$a',
) as $fn => $args) {
    $body = array(
        '__get'                          => 'return $GLOBALS["view"][$k] ?? null;',
        'osc_get_preference'             => 'return $GLOBALS["prefs"][$k] ?? "";',
        'osc_language'                   => 'return "en_US";',
        'osc_current_admin_locale'       => 'return "en_US";',
        'osc_csrf_token_url'             => 'return "CSRFName=n&CSRFToken=t";',
        'osc_asset_url_versioned'        => 'return $u;',
        'osc_current_admin_theme_js_url' => 'return "js/" . $f;',
    )[$fn] ?? 'return null;';
    if (!function_exists($fn)) {
        eval('function ' . $fn . '(' . $args . ') { ' . $body . ' }');
    }
}
if (!class_exists('View', false)) {
    class View
    {
        public static function getInstance(): self
        {
            return new self();
        }

        public function _exportVariableToView($k, $v): void
        {
            $GLOBALS['view'][$k] = $v;
        }
    }
}
foreach (array('hAdminUi', 'hFields') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
if (!function_exists('_e')) {
    function _e($key, $domain = 'core')
    {
        echo $key;
    }
}
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

$registry = \mindstellar\form\slot\FormSlotRegistry::getInstance();
$spec     = static fn (string $title, string $note): array => array(
    'title'   => $title,
    'applies' => 'every category',
    'note'    => $note,
    'groups'  => array('main' => 'Main', 'extra' => 'Extra'),
    'fields'  => array(
        array('name' => 'name', 'label' => 'Name', 'group' => 'main', 'modes' => array('required'), 'default' => 'required', 'words' => array('label')),
        array('name' => 'note', 'label' => 'Note', 'group' => 'extra', 'modes' => array('optional', 'off'), 'default' => 'optional', 'words' => array('label')),
    ),
);
$registry->register('alpha', $spec('Alpha form', 'Built-in alpha.'));
$registry->register('beta', $spec('Beta form', 'Built-in beta.'));

/** The page for the given custom fields and forms. */
$page = static function (array $fields, array $forms, array $cats = array(), array $loose = array()): string {
    $GLOBALS['view'] = array(
        'fields'                 => $fields,
        'groups'                 => $forms,
        'category_names'         => $cats,
        'category_tree'          => array(
            array('pk_i_id' => 5, 's_name' => 'Cars', 'categories' => array(array('pk_i_id' => 7, 's_name' => 'Vans <b>', 'categories' => array()))),
            array('pk_i_id' => 6, 's_name' => 'Boats', 'categories' => array()),
        ),
        'loose_field_categories' => $loose,
    );
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/fields/index.php';

    return (string) ob_get_clean();
};
$field = static fn (int $id, string $name, string $type = 'TEXT', int $req = 0): array => array('pk_i_id' => $id, 's_name' => $name, 'e_type' => $type, 'b_required' => $req);
$form  = static fn (int $id, string $name, array $fieldIds, array $catIds = array()): array => array('pk_i_id' => $id, 's_name' => $name, 'field_ids' => $fieldIds, 'category_ids' => $catIds);
$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);

    return new DOMXPath($doc);
};
$texts = static fn (DOMXPath $x, string $q, ?DOMNode $in = null): array => array_map(static fn ($n): string => trim($n->textContent), iterator_to_array($x->query($q, $in)));
$shape = static function (DOMXPath $x, DOMNode $node): array {
    $out = array();
    foreach ($x->query('.//*', $node) as $el) {
        $out[] = $el->nodeName . '.' . str_replace(' is-current', '', $el->getAttribute('class'));
    }

    return $out;
};

$fields = array($field(1, 'Make', 'TEXT', 1), $field(2, 'Model'), $field(3, 'Spare'));
$html   = $page($fields, array($form(10, 'Vehicles', array(1, 2), array(5, 6)), $form(11, 'Boats', array(1)), $form(12, 'Empty', array(), array(5))), array(5 => 'Cars', 6 => 'Vans'));
$x      = $dom($html);
$card   = static fn (string $attr): ?DOMNode => $x->query('//div[@id="forms-list"]/section[@' . $attr . ']')->item(0);
$row    = static fn (string $attr): ?DOMNode => $x->query('//div[@id="forms-list"]//li[@' . $attr . ']')->item(0);

harness_section('the New form dialog');
$dlg = $x->query('//dialog[@id="addDialog"]')->item(0);
check('it is on the page', $dlg !== null);
pin('the name is posted as group_name', 1, $x->query('.//input[@id="addDialogName"][@name="group_name"]', $dlg)->length);
pin('every category is a box, none ticked', array(3, 0), array($x->query('.//input[@name="categories[]"]', $dlg)->length, $x->query('.//input[@name="categories[]"][@checked]', $dlg)->length));
pin('the count line starts at 0 of 3', '0 of 3 selected', trim($x->query('.//*[@data-fb-tree-count]', $dlg)->item(0)->textContent));
pin('the foot has Cancel and Create form', array('Cancel', 'Create form'), $texts($x, './/div[@class="osc-dialog-actions"]/button', $dlg));
check('a category name is escaped', str_contains($html, 'Vans &lt;b&gt;') && !str_contains($html, 'Vans <b>'));
pin('its only other control is the Name box (no copy-another-form choice)', 1, $x->query('.//input[not(@name="categories[]")][not(@type="search")] | .//select | .//textarea', $dlg)->length);

harness_section('built-in forms come from the registry');
pin('one built-in card per registered form, in order, before the custom forms', array('alpha', 'beta', '', '', ''), array_map(
    static fn ($n) => $n->getAttribute('data-fb-slot'),
    iterator_to_array($x->query('//div[@id="forms-list"]/section'))
));
pin('both built-in cards have the same look', $shape($x, $card('data-fb-slot="alpha"')), $shape($x, $card('data-fb-slot="beta"')));
pin('each says Built in once', array(array('Built in'), array('Built in')), array($texts($x, './/span[@class="fb-tag"]', $card('data-fb-slot="alpha"')), $texts($x, './/span[@class="fb-tag"]', $card('data-fb-slot="beta"'))));
pin('each has one list per group, under its heading', array('Main', 'Extra'), $texts($x, './h3[@class="fb-group"][following-sibling::ul[1][@class="fb-rows"]]', $card('data-fb-slot="alpha"')));
$ids = array_map(static fn ($n) => $n->getAttribute('id'), iterator_to_array($x->query('//*[@id]')));
pin('no id repeats', array(), array_keys(array_filter(array_count_values($ids), static fn ($n) => $n > 1)));
pin('the first card is the current one', 'alpha', $x->query('//section[contains(@class,"is-current")]')->item(0)?->getAttribute('data-fb-slot'));

harness_section('one row look');
pin('built-in and custom rows have the same shape', $shape($x, $row('data-builtin="note"')), $shape($x, $row('data-field-id="2"')));
pin('a custom row has its type and pill', array('Text', 'Optional'), array_merge($texts($x, './/span[@class="fb-type"]', $row('data-field-id="2"')), $texts($x, './/span[contains(@class,"osc-status")]', $row('data-field-id="2"'))));
pin('a required custom field says Required', array('Required'), $texts($x, './/span[contains(@class,"osc-status")]', $row('data-field-id="1"')));
pin('a shared field names the other form', array('Also in Boats'), $texts($x, './/span[@class="fb-name"]/small', $row('data-field-id="1"')));
pin('a field in one form has no Also in line', array(), $texts($x, './/span[@class="fb-name"]/small', $row('data-field-id="2"')));

harness_section('empty form');
pin('an empty form prints the quiet line with its categories', array('No fields yet. Fields you add show on Cars listings.'), $texts($x, './div[@class="fb-card-foot"]/p[@class="fb-quiet"]', $card('data-fb-form="12"')));
pin('a form with fields has none', array(), $texts($x, './div[@class="fb-card-foot"]/p[@class="fb-quiet"]', $card('data-fb-form="10"')));
pin('Shown on line names the categories', 'Shown on: Cars, Vans', $texts($x, './/span[@class="fb-cats-names"]', $card('data-fb-form="10"'))[0] ?? null);
pin('a form with no categories says so', 'fb-cats is-none', $x->query('.//button[contains(@class,"fb-cats")]', $card('data-fb-form="11"'))->item(0)?->getAttribute('class'));

harness_section('summary and navigator');
pin('summary counts match a custom form', 'Vehicles · 2 fields · 1 required', $texts($x, '//template[@data-fb-summary="form-10"]/p[@class="fb-summary"]')[0] ?? null);
pin('summary counts match a built-in form', 'Alpha form · 2 fields · 1 required', $texts($x, '//template[@data-fb-summary="slot-alpha"]/p[@class="fb-summary"]')[0] ?? null);
pin('the pane starts on the first form', 'Alpha form · 2 fields · 1 required', $texts($x, '//*[@data-fb-summary-slot]/p[@class="fb-summary"]')[0] ?? null);
pin('a form made on this visit has a blank summary with a Change button', 'form', $x->query('//template[@data-fb-summary="form-0"]//button')->item(0)?->getAttribute('data-fb-edit'));
pin('the navigator has an item for every form', array('#fb-slot-alpha', '#fb-slot-beta', '#fb-form-10', '#fb-form-11', '#fb-form-12'), array_map(static fn ($n) => strstr($n->getAttribute('href'), '#'), iterator_to_array($x->query('//nav//ul[1]//a[@class="fb-nav-item"]'))));
pin('the Forms tab counts built-in and custom forms', array('5'), $texts($x, '//a[@aria-current="page"]/span[contains(@class,"osc-count")]'));
pin('the tabs are Forms, All fields (with the field count) and Submissions', array('Forms 5', 'All fields 3', 'Submissions'), $texts($x, '//*[contains(@class,"osc-tabnav")]//a'));
pin('the navigator ends with All fields (the field count) and Submissions', array('All fields 3', 'Submissions'), $texts($x, '//ul[@class="fb-nav-more"]//a'));
pin('the more links go to the other tabs', array('action=fields', 'action=submissions'), array_map(static fn ($n) => substr($n->getAttribute('href'), strpos($n->getAttribute('href'), 'action=')), iterator_to_array($x->query('//ul[@class="fb-nav-more"]//a'))));
pin('built-in forms have the lock in the navigator and on the card', array(array(1, 1), array(1, 1)), array_map(
    static fn (string $slot): array => array($x->query('//a[contains(@href,"#fb-slot-' . $slot . '")]//i[contains(@class,"bi-lock-fill")]')->length, $x->query('//section[@data-fb-slot="' . $slot . '"]//span[@class="fb-tag"]/i[contains(@class,"bi-lock-fill")]')->length),
    array('alpha', 'beta')
));
pin('only a form shown nowhere has the warning icon in the navigator', array(array('#fb-form-11'), 0), array(
    array_map(static fn ($n) => strstr($n->getAttribute('href'), '#'), iterator_to_array($x->query('//nav//a[@class="fb-nav-item"][.//i[contains(@class,"bi-exclamation-circle")]]'))),
    $x->query('//a[contains(@href,"#fb-form-10")]//i')->length,
));
pin('the summary head has More actions and the summary has both tabs', array(1, array('Edit', 'Preview')), array(
    $x->query('//aside[@id="fb-pane"]/div[@class="fb-pane-head"]/button[contains(@class,"fb-more")]')->length, $texts($x, '//aside[@id="fb-pane"]/div[@class="fb-pane-tabs"]/button'),
));
pin('one Add field popover is printed in a template, and each Add field button opens a dialog', array(1, 'dialog'), array(
    $x->query('//template[@id="fb-tpl-pop"]')->length, $x->query('//button[@data-fb-add]')->item(0)?->getAttribute('aria-haspopup'),
));

harness_section('text');
pin('the intro line is exact', array("Edit your site's forms: rename or switch off built-in fields, and add your own."), $texts($x, '//p[@class="fb-intro"]'));
$GLOBALS['prefs']['form_slot_alpha'] = (string) json_encode(array('v' => 1, 'fields' => array('note' => array('locale' => array('en_US' => array('label' => '<b>Memo</b>"x'))))));
$evil = $page(array($field(1, '<i>Bad</i>"', 'TEXT')), array($form(10, '<u>Form</u>', array(1))), array());
$ex   = $dom($evil);
pin('a saved label shows as text', '<b>Memo</b>"x', $texts($ex, '//li[@data-builtin="note"]//span[@class="fb-name"]/b')[0] ?? null);
pin('field and form names show as text', array('<i>Bad</i>"', '<u>Form</u>'), array($texts($ex, '//li[@data-field-id="1"]//span[@class="fb-name"]/b')[0] ?? null, trim((string) $ex->query('//section[@data-fb-form="10"]//h2/text()')->item(0)?->nodeValue)));

harness_section('scripts');
pin('no inline script but the JSON config', array('application/json'), array_map(static fn ($n) => $n->getAttribute('type'), iterator_to_array($x->query('//script'))));
pin('no inline handlers', 0, $x->query('//@*[starts-with(name(),"on")]')->length);
$config = json_decode((string) $ex->query('//script[@id="fb-config"]')->item(0)?->textContent, true);
check('the config is valid JSON with the add-menu fields', is_array($config) && count($config['fields']) === 1 && isset($config['strings']['saving']));
check('the config keeps markup from ending the script', !preg_match('#<script type="application/json" id="fb-config">[^<]*<(?!/script>)#', $evil));
$reuse = $dom((string) ($config['fields'][0]['row'] ?? ''));
pin('a reuse entry holds its finished row, escaped', '<i>Bad</i>"', $texts($reuse, '//li[@data-field-id="1"]//span[@class="fb-name"]/b')[0] ?? null);
$holes = static fn (string $id): array => array_values(array_unique(preg_match('#<template id="' . $id . '">(.*?)</template>#s', $html, $m) ? (preg_match_all('/__(id|name|type)__/', $m[1], $all) ? $all[0] : array()) : array()));
pin('the card, nav and row templates hold the placeholders the script fills', array(array('__id__', '__name__'), array('__id__', '__name__'), array('__id__', '__name__', '__type__')), array(
    $holes('fb-tpl-card'), $holes('fb-tpl-nav'), $holes('fb-tpl-row'),
));

exit(harness_result());

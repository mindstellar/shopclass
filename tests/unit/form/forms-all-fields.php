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
 * The Forms > All fields page, rendered by the real template: one row per field with its type, a chip per
 * form, the orphan marked, the filter column, the summary counts and the field editor with no form.
 *
 * DB-free.  Usage: php tests/unit/form/forms-all-fields.php
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OC_ADMIN', true);
error_reporting(E_ALL & ~E_DEPRECATED);

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once __DIR__ . '/../../lib/forms-browser.php';

forms_browser_register_builtins();

$evil   = '<b>"x';
$fields = array();
for ($i = 1; $i <= 26; $i++) {
    $fields[] = array(
        'pk_i_id' => $i, 's_name' => $i === 3 ? $evil : 'Field ' . $i, 'e_type' => $i % 2 ? 'TEXT' : 'DROPDOWN',
        'b_required' => 0, 'b_searchable' => $i <= 9 ? 1 : 0, 's_slug' => 'field_' . $i, 's_options' => '', 's_meta' => '',
    );
}
// Field 1 is in two forms, fields 2-25 in one, field 26 in none.
$forms = array(
    array('pk_i_id' => 10, 's_name' => 'Vehicles', 'field_ids' => range(1, 13), 'category_ids' => array(5)),
    array('pk_i_id' => 11, 's_name' => 'Boats', 'field_ids' => array_merge(array(1), range(14, 25)), 'category_ids' => array()),
);
$html = forms_browser_view('all_fields.php', array('fields' => $fields, 'groups' => $forms, 'category_names' => array(5 => 'Cars'), 'loose_field_categories' => array()));
$doc  = new DOMDocument();
@$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
$x    = new DOMXPath($doc);
$text = static fn (string $q): array => array_map(static fn ($n): string => trim(preg_replace('/\s+/', ' ', $n->textContent)), iterator_to_array($x->query($q)));
$row  = static fn (int $id): ?DOMNode => $x->query('//tr[@data-field-id="' . $id . '"]')->item(0);
$cell = static fn (int $id, int $n): string => trim((string) $x->query('./td[' . $n . ']', $row($id))->item(0)?->textContent);

harness_section('the table');
pin('one row per field', 26, $x->query('//div[@class="fb-main"]//tbody/tr[@data-field-id]')->length);
pin('each row has its type label', array('Text', 'Dropdown'), array($cell(1, 2), $cell(2, 2)));
pin('a field name is text, not markup', $evil, $cell(3, 1));
pin('a field in two forms has one chip for each', array('Vehicles', 'Boats'), $text('//tr[@data-field-id="1"]//ul[@class="fb-chips"]/li'));
pin('a field in one form has one chip', array('Boats'), $text('//tr[@data-field-id="20"]//ul[@class="fb-chips"]/li'));
pin('the field in no form says so and has no chip', array('In no form', 0), array($cell(26, 3), $x->query('.//ul[@class="fb-chips"]/li', $row(26))->length));
pin('Filter is Yes only for searchable fields', array('Yes', '—'), array($cell(9, 4), $cell(10, 4)));
pin('rows carry what the Show filter reads', array('1', '1', '0', '0'), array($row(9)->getAttribute('data-fb-filter'), $row(9)->getAttribute('data-fb-used'), $row(10)->getAttribute('data-fb-filter'), $row(26)->getAttribute('data-fb-used')));

harness_section('the summary and the tabs');
pin('the summary counts the fields', '26 fields · 25 in a form · 1 in no form · 9 search filters', $text('//aside//p[@class="fb-summary"]')[0] ?? null);
pin('it lists the field in no form', array('Field 26'), $text('//aside//ul[@class="fb-chips"]/li'));
pin('the Show select counts each choice', array('All fields (26)', 'In no form (1)', 'Search filters (9)'), $text('//select[@id="fb-fields-show"]/option'));
pin('the Forms tab counts built-in and custom forms, All fields counts the fields', array('Forms 4', 'All fields 26'), $text('//*[contains(@class,"osc-tabnav")]//a'));
pin('the navigator marks All fields as current', array('All fields 26'), $text('//ul[@class="fb-nav-more"]//a[@aria-current="true"]'));
pin('the navigator lists every form and links to the Forms tab', array(true, true), array(
    $x->query('//nav//a[@class="fb-nav-item"][contains(@href,"page=cfields#fb-form-10")]')->length === 1,
    $x->query('//nav//a[@class="fb-nav-item"][contains(@href,"page=cfields#fb-builtin-alpha")]')->length === 1,
));
pin('the pane has no Edit and Preview tabs', 0, $x->query('//aside//*[@role="tab"]')->length);
pin('the page has one search box, above the table', array('fb-fields-search'), array_map(static fn (DOMNode $n): string => $n->getAttribute('id'), iterator_to_array($x->query('//input[@type="search"][not(ancestor::template)]'))));
pin('nothing on the page links to Submissions', 0, $x->query('//a[contains(@href,"action=submissions")]')->length);
pin('the page head has an Add field button and no New form', array(array('Add field'), 0), array($text('//div[@class="fb-head-actions"]//button[@aria-haspopup="dialog"]'), $x->query('//*[@data-fb-new]')->length));
// DOMDocument keeps a template's content as plain children.
$pop = '//template[@id="fb-tpl-pop"]';
pin('its popover has a name box and every type, and no reuse list', array(1, count(osc_field_types()), 0), array($x->query($pop . '//input')->length, $x->query($pop . '//button[@data-fb-type]')->length, $x->query($pop . '//ul')->length));

harness_section('a site with no fields');
$none = new DOMDocument();
@$none->loadHTML('<?xml encoding="utf-8"?>' . forms_browser_view('all_fields.php', array('fields' => array(), 'groups' => array(), 'category_names' => array(), 'loose_field_categories' => array())));
$nx = new DOMXPath($none);
pin('it says so, keeps the empty table out of sight and still offers Add field', array(1, 1, 1), array(
    $nx->query('//p[@id="fb-fields-none"][not(@hidden)]')->length, $nx->query('//div[contains(@class,"fb-main")]/div[contains(@class,"fb-table-wrap")][@hidden]')->length, $nx->query('//button[@data-fb-add]')->length,
));

harness_section('the editor with no form');
$editor = forms_browser_view('iframe.php', array('field' => $fields[0] + array('locale' => array(), 'width' => '', 'class' => '', 'rules' => array()), 'allFields' => $fields, 'form' => null, 'form_count' => 2));
$editorDoc = new DOMDocument();
@$editorDoc->loadHTML('<?xml encoding="utf-8"?>' . $editor);
$editorSub = trim((string) (new DOMXPath($editorDoc))->query('//div[@class="fb-pane-title"]/p')->item(0)?->textContent);
pin('its sub line names the type and the form count', 'Text · in 2 forms', $editorSub);
pin('it has no Remove from line and no tabs', array(0, 0), array(substr_count($editor, 'data-fb-remove-field'), substr_count($editor, 'role="tab"')));
pin('it still offers Delete everywhere', 1, substr_count($editor, 'data-fb-delete-field'));

exit(harness_result());

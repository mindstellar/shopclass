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
 * The Forms screen's shared markup pieces (fields/ui.php): escaping, one row for built-in
 * and custom fields, the accessible controls.
 *
 * Usage:  php tests/unit/form/forms-ui-parts.php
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
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';
require_once ABS_PATH . 'oc-admin/themes/modern/fields/ui.php';

$evil = '<b>"x';
$safe = '&lt;b&gt;&quot;x';
$dom  = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

    return new DOMXPath($doc);
};
$attr = static fn (DOMXPath $x, string $q, string $name): ?string => $x->query($q)->item(0)?->attributes?->getNamedItem($name)?->nodeValue;
$count = static fn (DOMXPath $x, string $q): int => $x->query($q)->length;

harness_section('escaping');
$parts = array(
    'pane'    => cfields_ui_pane($evil, $evil, ''),
    'sec'     => cfields_ui_sec($evil, '', ''),
    'fold'    => cfields_ui_fold($evil, $evil, ''),
    'field'   => cfields_ui_field($evil, '<i></i>', $evil, $evil),
    'input'   => cfields_ui_input($evil, $evil, $evil, array('placeholder' => $evil)),
    'select'  => cfields_ui_select($evil, $evil, array($evil => $evil), $evil),
    'btn'     => cfields_ui_btn('plain', $evil, array('data-x' => $evil)),
    'check'   => cfields_ui_check($evil, $evil, true, $evil, $evil),
    'quiet'   => cfields_ui_quiet($evil),
    'card'    => cfields_ui_card(array('form' => $evil, 'title' => $evil, 'count' => 2), ''),
    'rows'    => cfields_ui_rows(array('builtin' => $evil, 'group' => $evil), ''),
    'row'     => cfields_ui_row(array('builtin' => $evil, 'field' => $evil, 'name' => $evil, 'sub' => $evil, 'type' => $evil, 'mode' => 'required')),
    'seg'     => cfields_ui_segmented($evil, array($evil => $evil), $evil, $evil),
    'lang'    => cfields_ui_lang(array($evil => array($evil, true)), $evil),
);
foreach ($parts as $name => $html) {
    check($name . ' escapes text and attributes', !str_contains($html, '<b>"x') && str_contains($html, $safe), $html);
}

harness_section('one row for built-in and custom fields');
$custom  = $dom(cfields_ui_row(array('id' => 7, 'name' => 'Size', 'sub' => 'Also in Jobs', 'type' => 'Dropdown', 'mode' => 'optional')));
$builtin = $dom(cfields_ui_row(array('builtin' => 'listing', 'field' => 'title', 'name' => 'Title', 'sub' => 'Short text', 'type' => 'Text', 'mode' => 'optional')));
$shape = static function (DOMXPath $x): array {
    $out = array();
    foreach ($x->query('//li//*') as $el) {
        $out[] = $el->nodeName . '.' . $el->getAttribute('class');
    }

    return $out;
};
pin('same elements and classes in the same order', $shape($custom), $shape($builtin));
pin('custom row carries the field id only', array('7', ''), array($attr($custom, '//li', 'data-field-id'), (string) $attr($custom, '//li', 'data-fb-field')));
pin('a built-in row carries its form and field name', array('listing', 'title'), array($attr($builtin, '//li', 'data-fb-builtin'), $attr($builtin, '//li', 'data-fb-field')));

harness_section('row button');
pin('open button controls the pane, closed', array('fb-pane', 'false'), array($attr($custom, '//button[contains(@class,"fb-open")]', 'aria-controls'), $attr($custom, '//button[contains(@class,"fb-open")]', 'aria-expanded')));
$sel = $dom(cfields_ui_row(array('id' => 7, 'name' => 'Size', 'mode' => 'off', 'selected' => true)));
pin('selected off row is marked and expanded', array('fb-row is-off is-selected', 'true'), array($attr($sel, '//li', 'class'), $attr($sel, '//button[contains(@class,"fb-open")]', 'aria-expanded')));
pin('grip is a button in the tab order', array(1, null), array($count($custom, '//button[@class="fb-grip"]'), $attr($custom, '//button[@class="fb-grip"]', 'tabindex')));

harness_section('pill');
foreach (array('required' => 'Required', 'optional' => 'Optional', 'off' => 'Off') as $mode => $word) {
    $pill = $dom(cfields_ui_row(array('id' => 1, 'name' => 'x', 'mode' => $mode)));
    pin('pill ' . $mode . ' says ' . $word, $word, trim((string) $pill->query('//span[contains(@class,"osc-status")]')->item(0)?->textContent));
}

harness_section('fold');
$fold = $dom(cfields_ui_fold('Layout and code', 'Auto width · no CSS class', '<input name="x">'));
pin('fold is a closed details with its value in the summary', array('Auto width · no CSS class', 0, 1), array(
    $fold->query('//details[@class="fb-fold"]/summary/span[@class="fb-fold-value"]')->item(0)?->textContent,
    $count($fold, '//details[@open]'),
    $count($fold, '//details/div[@class="fb-fold-body"]/input[@name="x"]'),
));

harness_section('segmented control');
$seg = $dom(cfields_ui_segmented('width', array('auto' => 'Auto', 'full' => 'Full'), 'full', 'Width'));
pin('radiogroup with a name', array('radiogroup', 'Width'), array($attr($seg, '//div', 'role'), $attr($seg, '//div', 'aria-label')));
pin('only the current option is checked', array('full'), array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($seg->query('//input[@type="radio"][@checked]'))));
foreach ($seg->query('//input[@type="radio"]') as $radio) {
    pin('option ' . $radio->getAttribute('value') . ' has its own label', 1, $count($seg, '//label[@for="' . $radio->getAttribute('id') . '"]'));
}

harness_section('pane');
$pane = $dom(cfields_ui_pane('Title', 'Sub', '<p id="b"></p>'));
pin('head, tabs, edit body, preview and foot in order', array('fb-pane-head', 'fb-pane-tabs', 'fb-pane-body', 'fb-preview-panel', 'fb-pane-foot'), array_map(static fn ($n) => $n->getAttribute('class'), iterator_to_array($pane->query('/html/body/div'))));
pin('head has Back, the heading and Close', array('fb-back', 'fb-x', 'Title'), array($attr($pane, '//div[@class="fb-pane-head"]/button[1]', 'class'), $attr($pane, '//div[@class="fb-pane-head"]/button[2]', 'class'), $pane->query('//h2')->item(0)?->textContent));
pin('the body holds the content', 1, $count($pane, '//div[@class="fb-pane-body"]/p[@id="b"]'));
pin('foot has Save and Cancel', array(1, 1), array($count($pane, '//div[@class="fb-pane-foot"]/button[@type="submit"]'), $count($pane, '//div[@class="fb-pane-foot"]/button[contains(@class,"fb-cancel")]')));
$summaryHead = $dom(cfields_ui_pane_head('Summary', '', false));
pin('a summary head has More actions, not Back or Close', array(0, 1), array($count($summaryHead, '//button[@class="fb-back" or @class="fb-x"]'), $count($summaryHead, '//button[contains(@class,"fb-more")][@aria-label="More actions"]/i[contains(@class,"bi-three-dots")]')));

harness_section('card and language picker');
$card = $dom(cfields_ui_card(array('builtin' => 'listing', 'title' => 'Listing basics', 'count' => 4), '<ul></ul>', 'foot'));
pin('a built-in card carries the form id, the tag and the count', array('listing', 'Built in', '4'), array(
    $attr($card, '//section', 'data-fb-builtin'), trim((string) $card->query('//span[@class="fb-tag"]')->item(0)?->textContent), $card->query('//*[contains(@class,"osc-count")]')->item(0)?->textContent,
));
pin('the body follows the head, the foot ends the card', array('div.fb-card-head', 'ul.', 'div.fb-card-foot'), array_map(static fn ($n) => $n->nodeName . '.' . $n->getAttribute('class'), iterator_to_array($card->query('//section/*'))));
$formCard = $dom(cfields_ui_card(array('form' => 3, 'title' => 'Jobs', 'count' => 0), ''));
pin('custom card carries the form id and no tag', array('3', 0), array($attr($formCard, '//section', 'data-fb-form'), $count($formCard, '//span[@class="fb-tag"]')));
$lang = $dom(cfields_ui_lang(array('en_US' => array('English', false), 'hi_IN' => array('Hindi', true)), 'en_US'));
pin('language picker is labelled, selects the current and marks saved words', array('Language', 'en_US', array('English', 'Hindi •')), array(
    trim((string) $lang->query('//label/text()')->item(0)?->nodeValue), $attr($lang, '//option[@selected]', 'value'),
    array_map(static fn ($n) => $n->textContent, iterator_to_array($lang->query('//option'))),
));

harness_section('button and inputs');
$btn = $dom(cfields_ui_btn('danger', 'Delete', array('data-fb-delete-form' => '5')));
pin('a button is type button with its kind and data', array('button', 'btn btn-outline-danger btn-sm', '5'), array($attr($btn, '//button', 'type'), $attr($btn, '//button', 'class'), $attr($btn, '//button', 'data-fb-delete-form')));
$select = $dom(cfields_ui_select('s', 'n', array('a' => 'A', 'b' => 'B'), 'b', array('data-fb-type' => true)));
pin('a select keeps the current option and bare attributes', array('b', true), array($attr($select, '//option[@selected]', 'value'), $select->query('//select')->item(0)?->hasAttribute('data-fb-type')));
$num = $dom(cfields_ui_input('n', 'cfg_min', '3', array('type' => 'number')));
pin('an input can change its type and keeps its value', array('number', '3'), array($attr($num, '//input', 'type'), $attr($num, '//input', 'value')));

harness_section('icons');
pin('the Built in tag carries a lock', 1, $count($card, '//span[@class="fb-tag"]/i[contains(@class,"bi-lock-fill")]'));
pin('a custom card has no tag or lock', 0, $count($formCard, '//i[contains(@class,"bi-lock-fill")]'));
$nav = $dom(cfields_ui_nav_item(array('href' => '#fb-builtin-listing', 'name' => 'Listing basics', 'count' => 10, 'lock' => true))
    . cfields_ui_nav_item(array('href' => '#fb-form-3', 'name' => 'Boats', 'sub' => 'Not shown anywhere yet', 'count' => 0, 'warn' => true))
    . cfields_ui_nav_item(array('href' => '#fb-form-4', 'name' => 'Jobs', 'count' => 2))
    . cfields_ui_nav_item(array('href' => '?page=cfields&action=fields', 'name' => 'All fields', 'icon' => 'bi-collection', 'count' => 25, 'current' => true)));
pin('a built-in form in the nav has the lock after its name', 1, $count($nav, '//a[@href="#fb-builtin-listing"]//i[contains(@class,"bi-lock-fill")]'));
pin('a form shown nowhere has the warning icon', 1, $count($nav, '//a[@href="#fb-form-3"]//i[contains(@class,"bi-exclamation-circle") and contains(@class,"fb-warn")]'));
pin('a form shown on categories has neither icon', 0, $count($nav, '//a[@href="#fb-form-4"]//i'));
pin('the name stays the first text of the nav name (a script renames it there)', 'Boats', trim((string) $nav->query('//a[@href="#fb-form-3"]/span[@class="fb-nav-name"]/text()')->item(0)?->nodeValue));
pin('a more link leads with its icon and has a count', array(1, '25', 'true'), array(
    $count($nav, '//a[contains(@href,"action=fields")]/span/i[contains(@class,"bi-collection")]'),
    trim((string) $nav->query('//a[contains(@href,"action=fields")]/span[contains(@class,"osc-count")]')->item(0)?->textContent),
    $attr($nav, '//a[contains(@href,"action=fields")]', 'aria-current'),
));
$icons = CFIELDS_UI_MODE_ICONS;
$segIcons = $dom(cfields_ui_segmented('mode', array('required' => 'Required', 'optional' => 'Optional', 'off' => 'Off'), 'optional', 'Show this field', $icons));
pin('the segmented control prints one icon per option', array('bi-circle-fill', 'bi-circle', 'bi-eye-slash'), array_map(
    static fn ($n) => preg_replace('/^bi /', '', (string) $n->getAttribute('class')),
    iterator_to_array($segIcons->query('//label/i'))
));
pin('icons are hidden from screen readers and the label text is kept', array(3, 'Required'), array($count($segIcons, '//label/i[@aria-hidden="true"]'), trim((string) $segIcons->query('//label')->item(0)?->textContent)));
pin('a segmented control called without icons prints none', 0, $count($seg, '//label/i'));
pin('the pane tabs are Edit with a sliders icon and Preview with an eye', array('Edit', 'bi-sliders', 'Preview', 'bi-eye'), array(
    trim((string) $pane->query('//button[@data-fb-tab="edit"]')->item(0)?->textContent), $pane->query('//button[@data-fb-tab="edit"]/i')->item(0)?->getAttribute('class') === 'bi bi-sliders' ? 'bi-sliders' : '',
    trim((string) $pane->query('//button[@data-fb-tab="preview"]')->item(0)?->textContent), $pane->query('//button[@data-fb-tab="preview"]/i')->item(0)?->getAttribute('class') === 'bi bi-eye' ? 'bi-eye' : '',
));

harness_section('pane tabs');
pin('a tablist with one tab for each panel, Edit selected', array('tablist', 'true', 'false'), array($attr($pane, '//div[@class="fb-pane-tabs"]', 'role'), $attr($pane, '//button[@data-fb-tab="edit"]', 'aria-selected'), $attr($pane, '//button[@data-fb-tab="preview"]', 'aria-selected')));
foreach (array('edit' => 'fb-pane-body', 'preview' => 'fb-preview-panel') as $tabId => $panelClass) {
    $panelId = $attr($pane, '//button[@data-fb-tab="' . $tabId . '"]', 'aria-controls');
    pin($tabId . ' tab controls a tabpanel it labels', array('tabpanel', $attr($pane, '//button[@data-fb-tab="' . $tabId . '"]', 'id'), $panelClass), array(
        $attr($pane, '//*[@id="' . $panelId . '"]', 'role'), $attr($pane, '//*[@id="' . $panelId . '"]', 'aria-labelledby'), $attr($pane, '//*[@id="' . $panelId . '"]', 'class'),
    ));
}
pin('the preview panel starts hidden and empty', array(true, ''), array($pane->query('//div[@class="fb-preview-panel"]')->item(0)?->hasAttribute('hidden'), trim((string) $pane->query('//div[@class="fb-preview-panel"]')->item(0)?->textContent)));

harness_section('add field popover');
osc_register_field_type('acme.rating', array('label' => 'Star <rating>"', 'storage' => 'NUMBER'));
$grid = $dom(cfields_ui_type_grid());
$registered = array_keys(osc_field_types());
pin('the grid has a button for every registered type, plugin types included', $registered, array_map(static fn ($n) => $n->getAttribute('data-fb-type'), iterator_to_array($grid->query('//button[contains(@class,"fb-type-btn")]'))));
pin('a type with an icon uses the registry icon with the bi- prefix', 'bi bi-hash', $grid->query('//button[@data-fb-type="NUMBER"]/i')->item(0)?->getAttribute('class'));
pin('a type with no icon gets the text-box icon', 'bi bi-input-cursor', $grid->query('//button[@data-fb-type="acme.rating"]/i')->item(0)?->getAttribute('class'));
pin('the type label is text, not markup', 'Star <rating>"', trim((string) $grid->query('//button[@data-fb-type="acme.rating"]')->item(0)?->textContent));
$pop = $dom(cfields_ui_pop());
pin('the popover is a hidden dialog with a search box, error line, grid and reuse list in order', array('dialog', true, 'fb-pop-search', 'fb-pop-error fb-quiet', 'fb-pop-title', 'fb-types', 'fb-pop-title', 'fb-reuse'), array(
    $attr($pop, '//div[contains(@class,"fb-pop")]', 'role'), $pop->query('//div[contains(@class,"fb-pop")]')->item(0)?->hasAttribute('hidden'),
    ...array_map(static fn ($n) => $n->getAttribute('class'), iterator_to_array($pop->query('//div[contains(@class,"fb-pop")]/*'))),
));
pin('the search box has an icon and a label', array(1, 1), array($count($pop, '//label[contains(@class,"fb-pop-search")]/i[contains(@class,"bi-search")]'), $count($pop, '//label/span[@class="visually-hidden"]')));
pin('the error line speaks as an alert and is hidden', array('alert', true), array($attr($pop, '//p[contains(@class,"fb-pop-error")]', 'role'), $pop->query('//p[contains(@class,"fb-pop-error")]')->item(0)?->hasAttribute('hidden')));

harness_section('preview');
$pv = cfields_ui_preview($evil, cfields_ui_pv_field(array('key' => 5, 'label' => $evil, 'req' => true, 'half' => true, 'on' => true, 'help' => $evil, 'controlHtml' => '<input>')) . cfields_ui_pv_field(array('key' => 'title', 'label' => 'Title')), 'Hint');
$pvx = $dom($pv);
pin('the preview is inert, with the form name and a grid of fields', array(true, $evil, 2), array($pvx->query('//div[@class="fb-preview"]')->item(0)?->hasAttribute('inert'), $pvx->query('//div[@class="fb-preview"]/h3')->item(0)?->textContent, $count($pvx, '//div[@class="fb-pv-grid"]/div[contains(@class,"fb-pv-field")]')));
pin('a field says half width, outlined, and which field it is', array('fb-pv-field is-half is-on', '5'), array($attr($pvx, '//div[contains(@class,"fb-pv-field")]', 'class'), $attr($pvx, '//div[contains(@class,"fb-pv-field")]', 'data-fb-pv')));
pin('a required field has a starred label, an optional one does not', array(1, 0), array($count($pvx, '//div[@data-fb-pv="5"]//span[@class="fb-req"]'), $count($pvx, '//div[@data-fb-pv="title"]//span[@class="fb-req"]')));
pin('the hint is text', $evil, $pvx->query('//div[@data-fb-pv="5"]/small')->item(0)?->textContent);

harness_section('category tree');
$tree = $dom(cfields_ui_cat_tree(array(
    array('pk_i_id' => 1, 's_name' => 'Vehicles', 'categories' => array(array('pk_i_id' => 2, 's_name' => 'Cars'), array('pk_i_id' => 3, 's_name' => $evil))),
    array('pk_i_id' => 4, 's_name' => 'Jobs'),
), array(3)));
pin('the top line counts the selection against every category', '1 of 4 selected', trim((string) $tree->query('//span[@data-fb-tree-count]')->item(0)?->textContent));
pin('every category is a categories[] checkbox, the selected one ticked', array(array('1', '2', '3', '4'), array('3')), array(
    array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($tree->query('//input[@type="checkbox"][@name="categories[]"]'))),
    array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($tree->query('//input[@checked]'))),
));
pin('only a parent has a fold button, closed and named', array(1, 'false', 'Subcategories of Vehicles'), array($count($tree, '//button[contains(@class,"fb-tree-fold")]'), $attr($tree, '//button[contains(@class,"fb-tree-fold")]', 'aria-expanded'), $attr($tree, '//button[contains(@class,"fb-tree-fold")]', 'aria-label')));
pin('children sit in a list under their parent', array('Cars', $evil), array_map(static fn ($n) => trim($n->textContent), iterator_to_array($tree->query('//li/ul//label'))));
pin('a find box sits in the top line', 1, $count($tree, '//div[@class="fb-tree-top"]/input[@type="search"]'));
pin('no categories prints a quiet line', 'There are no categories yet.', trim((string) $dom(cfields_ui_cat_tree(array(), array()))->query('//p[@class="fb-quiet"]')->item(0)?->textContent));

harness_section('all fields table');
$table = $dom(cfields_ui_fields_table(array(
    array('id' => 7, 'name' => $evil, 'type' => 'Text', 'forms' => array('Jobs', 'Boats'), 'filter' => true, 'position' => 0),
    array('id' => 8, 'name' => 'Spare', 'type' => 'Number', 'forms' => array(), 'filter' => false, 'position' => 1),
)));
pin('the head names Field, Type, Used in and Filter', array('Field', 'Type', 'Used in', 'Filter'), array_map(static fn ($n) => trim($n->textContent), iterator_to_array($table->query('//th'))));
pin('a row carries the field id and shows its name as text', array('7', $evil), array($attr($table, '//tr[@data-field-id="7"]', 'data-field-id'), $table->query('//tr[@data-field-id="7"]//button')->item(0)?->textContent));
pin('a field in forms has one chip for each', array('Jobs', 'Boats'), array_map(static fn ($n) => $n->textContent, iterator_to_array($table->query('//tr[@data-field-id="7"]//ul[@class="fb-chips"]/li'))));
pin('a field in no form says so with a warning icon and no chip', array('In no form', 1, 0), array(
    trim((string) $table->query('//tr[@data-field-id="8"]//span[@class="fb-none"]')->item(0)?->textContent),
    $count($table, '//tr[@data-field-id="8"]//span[@class="fb-none"]/i[contains(@class,"bi-exclamation-circle")]'), $count($table, '//tr[@data-field-id="8"]//ul[@class="fb-chips"]/li'),
));
pin('Filter says Yes or a dash', array('Yes', '—'), array(trim((string) $table->query('//tr[@data-field-id="7"]/td[4]')->item(0)?->textContent), trim((string) $table->query('//tr[@data-field-id="8"]/td[4]')->item(0)?->textContent)));

harness_section('chips');
$chips = $dom(cfields_ui_chips(array($evil, 'Jobs')));
pin('a chip list holds one li each, as text', array($evil, 'Jobs'), array_map(static fn ($n) => $n->textContent, iterator_to_array($chips->query('//ul[@class="fb-chips"]/li'))));

exit(harness_result());

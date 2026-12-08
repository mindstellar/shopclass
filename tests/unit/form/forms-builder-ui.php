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
 * Forms > Manage forms in headless Chrome at 1920, 1440, 1024 and 390 wide: how many panes show, the phone
 * sheet, keyboard focus, and that every pane head, section title, row and pill looks the same.
 *
 * Usage: php tests/unit/form/forms-builder-ui.php   (skips when Chrome or puppeteer-core is missing)
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OC_ADMIN', true);
error_reporting(E_ALL & ~E_DEPRECATED);

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once __DIR__ . '/../../lib/forms-browser.php';

/**
 * Runs a driver body (inside an async function taking t, with r the reading) on the Forms screen.
 *
 * @param array<string,mixed> $opts width, dark, touch
 *
 * @return array<string,mixed>
 */
function forms_ui_run(string $body, array $opts = array()): array
{
    $file = tempnam(sys_get_temp_dir(), 'forms-drv');
    file_put_contents($file, "window.fbDriver = async function (t) {\nvar r = {};\n"
        . "var visible = function (el) { return !!el && getComputedStyle(el).display !== 'none' && el.getBoundingClientRect().width > 0; };\n"
        . "var openRow = async function (name) { t.row(name).querySelector('.fb-open').click(); await t.settle(); };\n"
        . "var box = function (el) { var s = getComputedStyle(el); var b = el.getBoundingClientRect(); return {h: Math.round(b.height * 10) / 10, w: Math.round(b.width * 10) / 10, size: s.fontSize, weight: s.fontWeight, spacing: s.letterSpacing, pad: s.padding}; };\n"
        . $body . "\nreturn r;\n};\n");
    $r = forms_browser_run($file, $opts);
    @unlink($file);

    return $r ?? array();
}

if (forms_browser_run('/dev/null') === null) {
    exit(harness_result());
}

harness_section('panes at each width');
foreach (array(1920 => 3, 1440 => 2, 1024 => 2, 390 => 1) as $width => $count) {
    $r = forms_ui_run("r.panes = ['.fb-nav', '.fb-list', '.fb-pane'].filter(function (s) { return visible(t.\$(s)); }).length;", array('width' => $width));
    pin($width . ' px shows ' . $count . ' panes', $count, $r['panes'] ?? null);
    pin($width . ' px has no script error', array(), $r['errors'] ?? null);
}

harness_section('phone sheet');
$r = forms_ui_run(<<<'JS'
await openRow('Note');
var pane = t.$('#fb-pane').getBoundingClientRect();
r.sheet = [Math.round(pane.left), Math.round(pane.top), Math.round(pane.width), Math.round(pane.height), window.innerWidth, window.innerHeight];
r.locked = document.body.style.overflow;
r.back = visible(t.$('.fb-back'));
r.x = visible(t.$('.fb-x'));
t.$('.fb-back').click();
await t.settle();
r.closed = !visible(t.$('#fb-pane'));
r.unlocked = document.body.style.overflow;
r.hash = location.hash;
JS, array('width' => 390, 'touch' => true));
pin('the sheet covers the whole phone screen', array(0, 0, 390, 900, 390, 900), $r['sheet'] ?? null);
pin('the page behind cannot scroll while it is open', 'hidden', $r['locked'] ?? null);
check('the sheet has Back and no close button', ($r['back'] ?? false) === true && ($r['x'] ?? true) === false);
check('Back closes it, frees the page and clears the hash', ($r['closed'] ?? false) === true && ($r['unlocked'] ?? 'x') === '' && ($r['hash'] ?? 'x') === '', json_encode($r));

harness_section('keyboard');
$r = forms_ui_run(<<<'JS'
var button = t.row('Make').querySelector('.fb-open');
button.focus();
await window.oscPress('Enter');
await t.settle();
r.titleFocused = document.activeElement.id === 'fb-pane-title';
r.opened = t.$('#fb-pane-title').textContent;
var name = t.$('[name="meta_s_name[en_US]"]');
name.focus();
name.value = 'Brand';
name.dispatchEvent(new Event('input', {bubbles: true}));
window.__replies.field_categories_post = {ok: 'Saved', text: 'Brand', field_id: '1', row: '<li class="fb-row" data-field-id="1"><button class="fb-open"><span class="fb-name"><b>Brand</b></span><span class="fb-type">Text</span><span class="osc-status status-new">Required</span></button></li>'};
t.$('.fb-pane-foot [type="submit"]').focus();
await window.oscPress('Enter');
await t.settle();
r.saved = t.$('form.fb-form .fb-save-note').textContent;
r.renamed = t.$$('.fb-row[data-field-id="1"] .fb-name b').map(function (b) { return b.textContent; });
t.$('#fb-pane-title').focus();
await window.oscPress('Escape');
await t.settle();
r.focusBack = document.activeElement.closest('.fb-row') ? document.activeElement.closest('.fb-row').querySelector('.fb-name b').textContent : null;
JS, array('width' => 1440));
pin('Enter opens the editor and focus moves to its heading', array(true, 'Make'), array($r['titleFocused'] ?? null, $r['opened'] ?? null));
pin('Enter on Save saves and shows Saved', 'Saved', $r['saved'] ?? null);
pin('every copy of the shared field is renamed', array('Brand', 'Brand'), $r['renamed'] ?? null);
pin('Escape returns focus to the row', 'Brand', $r['focusBack'] ?? null);

harness_section('one look in every panel');
foreach (array(1920, 1440, 1024, 390) as $width) {
    foreach (array(false, true) as $dark) {
        $r = forms_ui_run(<<<'JS'
var heads = {};
var looks = {};
var oldLook = [];
var look = function (el) { var b = box(el); delete b.w; return JSON.stringify(b); };
var scan = function (where) {
    var bad = t.$$('[style], .form-card, .field-chip, .card-header, [class*="chip-"], [class*="palette-"]').filter(function (el) { return !el.closest('#osc-out') && el !== document.body; });
    if (bad.length) { oldLook.push(where + ': ' + bad.map(function (el) { return el.className || el.getAttribute('style'); }).join(', ')); }
};
if (visible(t.$('#fb-pane'))) { heads.summary = box(t.$('.fb-pane-head')).h; }
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="10"]'));
if (visible(t.$('.fb-card[data-fb-form="10"] .fb-card-head'))) { heads.formCard = box(t.$('.fb-card[data-fb-form="10"] .fb-card-head')).h; }
window.oscForms.setCurrent(t.$('.fb-card[data-fb-builtin="alpha"]'));
if (visible(t.$('.fb-card[data-fb-builtin="alpha"] .fb-card-head'))) { heads.builtinCard = box(t.$('.fb-card[data-fb-builtin="alpha"] .fb-card-head')).h; }
if (visible(t.$('.fb-nav-title'))) {
    heads.nav = box(t.$('.fb-nav-title')).h;
}
scan('list');
var editors = [['Note', 'builtin'], ['Colour', 'field']];
for (var i = 0; i < editors.length; i++) {
    var name = editors[i][1];
    window.oscForms.setCurrent(t.row(editors[i][0]).closest('.fb-card'));
    await openRow(editors[i][0]);
    heads[name] = box(t.$('.fb-pane-head')).h;
    looks[name] = {
        title: look(t.$('.fb-sec-title')),
        seg: look(t.$('.fb-pane .osc-segmented label')),
        save: look(t.$('.fb-pane-foot [type="submit"]')),
        cancel: look(t.$('.fb-pane-foot .fb-cancel'))
    };
    scan(name);
    t.$('.fb-cancel').click();
    await t.settle();
}
t.$('.fb-card[data-fb-form="10"] [data-fb-edit="form"]').click();
await t.settle();
heads.form = box(t.$('.fb-pane-head')).h;
looks.form = { title: look(t.$('.fb-sec-title')), save: look(t.$('.fb-pane-foot [type="submit"]')), cancel: look(t.$('.fb-pane-foot .fb-cancel')) };
t.$('.fb-cancel').click();
await t.settle();
r.heads = heads;
r.looks = looks;
r.oldLook = oldLook;
var rows = {};
window.oscForms.setCurrent(t.$('.fb-card[data-fb-builtin="alpha"]'));
rows.builtin = look(t.row('Note').querySelector('.fb-open'));
rows.builtinPill = look(t.row('Note').querySelector('.osc-status'));
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="10"]'));
rows.custom = look(t.row('Colour').querySelector('.fb-open'));
rows.customPill = look(t.row('Colour').querySelector('.osc-status'));
r.rows = rows;
JS, array('width' => $width, 'dark' => $dark, 'touch' => $width === 390));
        $label = $width . ($dark ? ' dark' : ' light');
        $heads = (array) ($r['heads'] ?? array());
        $looks = (array) ($r['looks'] ?? array());
        pin($label . ': every pane head, card head and nav title is one height', array_fill_keys(array_keys($heads), $heads['builtin'] ?? 0), $heads);
        check($label . ': the list, the nav and the editors were measured', isset($heads['builtin'], $heads['field'], $heads['form']) && ($width < 1024 || isset($heads['summary'])) && ($width < 1600 || isset($heads['nav'])), json_encode($heads));
        foreach (array('title', 'save', 'cancel') as $part) {
            pin($label . ': ' . $part . ' looks the same in every editor', 1, count(array_unique(array_column(array_intersect_key($looks, array_flip(array('builtin', 'field', 'form'))), $part))), json_encode($looks));
        }
        pin($label . ': the built-in and custom editors share one segmented control', $looks['builtin']['seg'] ?? 'builtin', $looks['field']['seg'] ?? 'field');
        pin($label . ': no inline style or old look', array(), $r['oldLook'] ?? null);
        $rows = (array) ($r['rows'] ?? array());
        pin($label . ': built-in and custom rows match', $rows['builtin'] ?? null, $rows['custom'] ?? null);
        pin($label . ': their pills match', $rows['builtinPill'] ?? null, $rows['customPill'] ?? null);
    }
}

harness_section('one system: sizes, spacing, rings');
// The Add field popover, the category tree and the All fields table, put on the screen so they are measured with the rest.
require_once ABS_PATH . 'oc-admin/themes/modern/fields/ui.php';
$extra = json_encode(array(
    'tree'  => cfields_ui_cat_tree(array(array('pk_i_id' => 1, 's_name' => 'Vehicles', 'categories' => array(array('pk_i_id' => 2, 's_name' => 'Cars'))), array('pk_i_id' => 3, 's_name' => 'Jobs')), array(2)),
    'table' => cfields_ui_fields_table(array(array('id' => 1, 'name' => 'Make', 'type' => 'Text', 'forms' => array('Vehicles'), 'filter' => true, 'position' => 0), array('id' => 2, 'name' => 'Spare', 'type' => 'Number', 'forms' => array(), 'filter' => false, 'position' => 1))),
));
foreach (array(1920, 1440, 1024, 390) as $width) {
    foreach (array(false, true) as $dark) {
        $r = forms_ui_run('var extra = ' . $extra . ";\n" . <<<'JS'
var cs = function (el) { return getComputedStyle(el); };
var host = t.$('.fb-main');
host.insertAdjacentHTML('beforeend', extra.tree + extra.table);
var heights = function (sel) { return Array.from(new Set(t.$$(sel).map(function (el) { return Math.round(el.getBoundingClientRect().height * 10) / 10; }))); };
window.oscForms.setCollapsed(t.$('.fb-card[data-fb-form="12"]'), false);
t.$('.fb-card[data-fb-form="12"] [data-fb-add]').click();
r.popHeight = Math.round(t.$('.fb-pop').getBoundingClientRect().height);
r.typeHeights = heights('.fb-type-btn');
r.reuseHeights = heights('.fb-reuse-item');
r.popItems = [t.$$('.fb-type-btn').length, t.$$('.fb-reuse-item').length];
var typeLook = function (el) { var s = cs(el); return s.color + ' ' + s.fontSize; };
r.typeLooks = [typeLook(t.$('.fb-table td.fb-type')), typeLook(t.$('.fb-row .fb-type'))];
r.filterShown = t.$$('.fb-table .fb-filter').some(visible);
r.chipWrap = cs(t.$('.fb-table .fb-chips li')).whiteSpace;
var type = function (el) { var s = cs(el); return s.fontSize + '/' + s.lineHeight; };
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="10"]'));
var tag = t.$('.fb-tag');
var chip = t.$('.fb-chips li');
var look = function (el) { var s = cs(el); return [s.fontSize, s.borderRadius, s.borderTopWidth, s.paddingLeft, s.lineHeight].join('|'); };
r.chips = tag && chip ? [look(tag), look(chip)] : null;
await openRow('Note');
r.cardTitle = type(t.$('.fb-card-title'));
r.paneTitle = type(t.$('.fb-pane-title h2'));
r.cardMeta = type(t.$('.fb-card-meta'));
r.paneMeta = type(t.$('.fb-pane-title p'));
var small = ['.fb-table th', '.fb-pane-tab', '.fb-tree-top', '.fb-tree-n', '.fb-none', '.fb-pv-field label', '.fb-name small', '.fb-type', '.fb-nav-name small', '.fb-hint', '.fb-fold-value', '.fb-card-meta', '.fb-pane-title p', '.fb-quiet', '.fb-note', '.fb-chips li', '.fb-tag', '.fb-danger p'];
r.smallSizes = Array.from(new Set(small.flatMap(function (sel) { return t.$$(sel).map(function (el) { return cs(el).fontSize; }); }))).sort();
var labels = ['.fb-sec-title', '.fb-group', '.fb-nav-title', '.fb-fold > summary b', '.fb-pop-title'];
r.labelSizes = Array.from(new Set(labels.flatMap(function (sel) { return t.$$(sel).map(function (el) { return cs(el).fontSize; }); })));
var heads = t.$$('.fb-pane .fb-sec-head').map(function (el) { return box(el).h; });
r.secHeads = heads;
r.langRows = t.$$('.fb-pane .fb-sec-head .fb-lang').length;
var emptyCard = t.$('.fb-card[data-fb-form="12"]');
r.emptyFoot = emptyCard ? emptyCard.querySelectorAll('.fb-card-foot > .fb-quiet').length + ':' + emptyCard.querySelectorAll(':scope > .fb-quiet').length : null;
var tabs = t.$('.osc-tabnav-scroll').getBoundingClientRect();
r.tabGap = Math.round(t.$('.fb-layout').getBoundingClientRect().top - tabs.bottom);
t.$('.fb-cancel').click();
await t.settle();
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="10"]'));
var rowEl = t.row('Make');
var grip = rowEl.querySelector('.fb-grip');
grip.focus();
r.ringRow = [cs(rowEl).outlineStyle, cs(rowEl).outlineWidth, cs(grip).outlineStyle];
var rect = rowEl.getBoundingClientRect();
var gr = grip.getBoundingClientRect();
r.ringWrapsGrip = gr.left >= rect.left && gr.right <= rect.right;
rowEl.querySelector('.fb-open').focus();
r.ringOpen = [cs(rowEl).outlineStyle, cs(rowEl.querySelector('.fb-open')).outlineStyle];
var field = t.$('.fb-pane .fb-field > label');
await openRow('Make');
var segLabel = t.$$('.fb-pane .fb-field').find(function (f) { return f.querySelector('.osc-segmented') && f.querySelector('label').textContent === 'Show this field'; });
r.customHint = segLabel ? segLabel.querySelectorAll(':scope > .fb-hint').length : -1;
t.$('.fb-cancel').click();
await t.settle();
await openRow('Note');
var builtinField = t.$$('.fb-pane .fb-field').find(function (f) { return f.querySelector('.osc-segmented'); });
r.builtinHint = builtinField ? builtinField.querySelectorAll(':scope > .fb-hint').length : -1;
t.$('.fb-cancel').click();
await t.settle();
t.$('.fb-card[data-fb-form="10"] [data-fb-edit="form"]').click();
await t.settle();
var nameLabel = t.$('.fb-pane .fb-field > label');
var pickerLabel = t.$('.fb-pane .fb-field[role="group"] > label');
r.pickerLabel = pickerLabel ? [cs(pickerLabel).fontSize, cs(pickerLabel).fontWeight, cs(pickerLabel).color] : null;
r.nameLabel = [cs(nameLabel).fontSize, cs(nameLabel).fontWeight, cs(nameLabel).color];
var treeTop = t.$('.fb-pane .fb-tree-top');
r.treeTop = treeTop ? [cs(treeTop).fontSize, cs(treeTop).fontWeight] : null;
r.treeRows = Array.from(new Set(t.$$('.fb-pane .fb-tree-row').map(function (el) { return Math.round(el.getBoundingClientRect().height); })));
t.$('.fb-cancel').click();
await t.settle();
window.oscForms.setCurrent(t.$('.fb-card[data-fb-builtin="alpha"]'));
await openRow('Place');
var choice = t.$('.fb-pane .fb-choice');
r.choiceCard = choice ? [cs(choice).borderRadius, cs(choice).paddingTop, cs(choice).borderTopWidth, Math.round(choice.getBoundingClientRect().height)] : null;
r.choiceMeta = cs(t.$('.fb-card-meta')).fontSize;
JS, array('width' => $width, 'dark' => $dark, 'touch' => $width === 390, 'list' => true));
        $label = $width . ($dark ? ' dark' : ' light');
        check($label . ': the run read the screen', isset($r['cardTitle'], $r['tabGap']), json_encode($r));
        pin($label . ': card title and pane title have one size and line height', $r['cardTitle'] ?? 'card', $r['paneTitle'] ?? 'pane');
        pin($label . ': card meta and pane meta have one size and line height', $r['cardMeta'] ?? 'card', $r['paneMeta'] ?? 'pane');
        check($label . ': small text uses one size', count((array) ($r['smallSizes'] ?? array())) === 1, json_encode($r['smallSizes'] ?? null));
        check($label . ': caps labels use one size, another from the small text', count((array) ($r['labelSizes'] ?? array())) === 1 && ($r['labelSizes'] ?? array()) !== ($r['smallSizes'] ?? array()), json_encode($r['labelSizes'] ?? null));
        $sec = (array) ($r['secHeads'] ?? array());
        check($label . ': the editor has a Language row, and every section heading row is as tall as the others', ($r['langRows'] ?? 0) > 0 && $sec !== array() && count(array_unique($sec)) === 1, json_encode($sec));
        check($label . ': the screen shows chips', ($r['chips'] ?? null) !== null, json_encode($r['chips'] ?? null));
        pin($label . ': the tag and the chips look alike', $r['chips'][0] ?? 'tag', $r['chips'][1] ?? 'chip');
        check($label . ': the popover is open and has type buttons and reuse items', ($r['popHeight'] ?? 0) > 0 && ($r['popItems'][0] ?? 0) > 3 && ($r['popItems'][1] ?? 0) > 0, json_encode(array($r['popHeight'] ?? null, $r['popItems'] ?? null)));
        check($label . ': every type button is as tall as the others', count((array) ($r['typeHeights'] ?? array())) === 1 && ($r['typeHeights'][0] ?? 0) > 0, json_encode($r['typeHeights'] ?? null));
        check($label . ': every reuse item is as tall as the others', count((array) ($r['reuseHeights'] ?? array())) === 1 && ($r['reuseHeights'][0] ?? 0) > 0, json_encode($r['reuseHeights'] ?? null));
        pin($label . ': an empty form has its text in the foot line only', '1:0', $r['emptyFoot'] ?? null);
        pin($label . ': the table type label looks like a row\'s', $r['typeLooks'][1] ?? 'row', $r['typeLooks'][0] ?? 'table');
        pin($label . ': chips stay on one line, and the Filter column shows only above phone width', array('nowrap', $width !== 390), array($r['chipWrap'] ?? null, $r['filterShown'] ?? null));
        $gap = (int) ($r['tabGap'] ?? 0);
        check($label . ': the tabs sit ' . ($width === 390 ? '14 to 18' : '20 to 24') . ' px above the panes', $width === 390 ? ($gap >= 14 && $gap <= 18) : ($gap >= 20 && $gap <= 24), (string) $gap);
        pin($label . ': the focus ring wraps the row, not the grip', array('solid', '2px', 'none'), $r['ringRow'] ?? null);
        pin($label . ': the grip sits inside the ring', true, $r['ringWrapsGrip'] ?? null);
        pin($label . ': the open button has no ring of its own', array('solid', 'none'), $r['ringOpen'] ?? null);
        pin($label . ': both editors print the hint under Show this field', array(1, 1), array($r['customHint'] ?? null, $r['builtinHint'] ?? null));
        pin($label . ': the category picker label reads like a field label', $r['nameLabel'] ?? 'name', $r['pickerLabel'] ?? 'picker');
        check($label . ': the category rows are all as tall', count((array) ($r['treeRows'] ?? array())) === 1, json_encode($r['treeRows'] ?? null));
        pin($label . ': the tree count line is plain meta text', array($r['choiceMeta'] ?? 'meta', '400'), $r['treeTop'] ?? 'tree');
    }
}

harness_section('the New form dialog');
$r = forms_ui_run(<<<'JS'
t.$('[data-fb-new="form"]').click();
await t.settle();
r.width = Math.round(t.$('#addDialog').getBoundingClientRect().width) === Math.round(34 * parseFloat(getComputedStyle(document.documentElement).fontSize));
r.nameTaller = t.$('#addDialogName').getBoundingClientRect().height > t.$('#addDialog .fb-tree-top input').getBoundingClientRect().height;
var row = t.$('#addDialog .fb-tree-row');
var mid = function (el) { var b = el.getBoundingClientRect(); return b.top + b.height / 2; };
r.boxOffset = Math.abs(mid(row.querySelector('input')) - mid(row.querySelector('.fb-check span')));
JS, array('width' => 1440, 'list' => true));
pin('the dialog is 34rem wide and its Name box is the standard size, above the small boxes', array(true, true), array($r['width'] ?? null, $r['nameTaller'] ?? null));
check('a tree checkbox sits on its label line', ($r['boxOffset'] ?? 9) <= 1.5, json_encode($r['boxOffset'] ?? null));

harness_section('switching forms');
foreach (array(1920, 1440) as $width) {
    $r = forms_ui_run(<<<'JS'
await openRow('Colour');
window.oscForms.switchTo(t.$('.fb-card[data-fb-form="11"]'));
await t.settle();
r.editor = !!t.$('form.fb-form');
r.summary = (t.$('.fb-summary') || {}).textContent || '';
r.current = t.$$('.fb-card.is-current').map(function (c) { return c.dataset.fbForm; });
r.shown = t.$$('.fb-card[data-fb-form]').filter(visible).length;
JS, array('width' => $width));
    pin($width . ' px: another form closes the editor', false, $r['editor'] ?? null);
    pin($width . ' px: the summary is the new form\'s', true, str_starts_with((string) ($r['summary'] ?? ''), 'Boats'));
    pin($width . ' px: that form is the only current one', array('11'), $r['current'] ?? null);
    if ($width === 1920) {
        pin('1920 px: only the current form shows', 1, $r['shown'] ?? null);
    }
}

harness_section('no script errors');
$r = forms_ui_run("await openRow('Note'); t.\$('.fb-cancel').click(); await t.settle();", array('width' => 1440));
pin('no script error', array(), $r['errors'] ?? null);

exit(harness_result());

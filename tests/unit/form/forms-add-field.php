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
 * The Add field popover on the real Forms page in headless Chrome: its parts, creating a field by type,
 * reusing one, the keyboard path and the phone layout.
 *
 * Usage: php tests/unit/form/forms-add-field.php   (skips when Chrome or puppeteer-core is missing)
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OC_ADMIN', true);
error_reporting(E_ALL & ~E_DEPRECATED);

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stubs.php';
require_once __DIR__ . '/../../lib/forms-browser.php';

/** Runs a driver body on the page with forms-list.js loaded; r is the reading. */
function add_field_run(string $body, int $width = 1440): array
{
    $file = tempnam(sys_get_temp_dir(), 'add-drv');
    file_put_contents($file, "window.fbDriver = async function (t) {\nvar r = {};\n"
        . "var pop = function () { return t.\$('.fb-card[data-fb-form=\"10\"] .fb-pop'); };\n"
        . "var openPop = async function () { t.\$('.fb-card[data-fb-form=\"10\"] [data-fb-add]').click(); await t.settle(); };\n"
        . "var press = async function (k) { await window.oscPress(k); await t.settle(); };\n"
        . "var names = function () { return t.\$\$('.fb-reuse li:not([hidden]) b', pop()).map(function (b) { return b.textContent; }); };\n"
        . $body . "\nreturn r;\n};\n");
    $r = forms_browser_run($file, array('width' => $width, 'list' => true));
    @unlink($file);

    return $r ?? array();
}

if (forms_browser_run('/dev/null') === null) {
    exit(harness_result());
}

harness_section('the popover');
$r = add_field_run(<<<'JS'
await openPop();
r.label = pop().getAttribute('aria-label');
r.expanded = t.$('.fb-card[data-fb-form="10"] [data-fb-add]').getAttribute('aria-expanded');
r.controls = t.$('.fb-card[data-fb-form="10"] [data-fb-add]').getAttribute('aria-controls') === pop().id;
r.focus = document.activeElement.type;
r.types = t.$$('.fb-type-btn', pop()).map(function (b) { return b.getAttribute('data-fb-type'); });
r.title = t.$('.fb-pop-title', pop()).textContent;
r.reuse = names();
var input = t.$('input', pop());
input.value = 'spa';
input.dispatchEvent(new Event('input', {bubbles: true}));
await t.settle();
r.titleTyped = t.$('.fb-pop-title', pop()).textContent;
r.narrowed = names();
input.value = 'zzz';
input.dispatchEvent(new Event('input', {bubbles: true}));
r.none = t.$('.fb-pop-none', pop()).hidden ? '' : t.$('.fb-pop-none', pop()).textContent;
JS);
pin('the dialog is named for the form and linked to its button', array('Add a field to Vehicles', 'true', true), array($r['label'] ?? null, $r['expanded'] ?? null, $r['controls'] ?? null));
pin('focus starts in the search box', 'search', $r['focus'] ?? null);
check('the grid lists every registered type', count((array) ($r['types'] ?? array())) === count(osc_field_types()) && in_array('DROPDOWN', (array) ($r['types'] ?? array()), true), json_encode($r['types'] ?? null));
pin('the reuse list leaves out fields already in the form', array('Spare'), $r['reuse'] ?? null);
pin('the title follows the typed name', array('Create a new field as', 'Create “spa” as'), array($r['title'] ?? null, $r['titleTyped'] ?? null));
pin('typing narrows the reuse list, and nothing matching says so', array(array('Spare'), 'Nothing matches.'), array($r['narrowed'] ?? null, $r['none'] ?? null));
pin('no script error', array(), $r['errors'] ?? null);

harness_section('where it opens');
foreach (array(1440, 390) as $width) {
    $r = add_field_run(<<<'JS'
var button = t.$('.fb-card[data-fb-form="10"] [data-fb-add]');
var box = async function (top) {
    document.body.style.paddingBlock = '1200px';
    window.scrollBy({top: button.getBoundingClientRect().top - top, behavior: 'instant'});
    await openPop();
    var p = pop().getBoundingClientRect();
    var b = button.getBoundingClientRect();
    button.click();
    await t.settle();
    return {above: p.bottom <= b.top, below: p.top >= b.bottom, inside: p.top >= 0 && p.bottom <= innerHeight};
};
r.high = await box(150);
r.low = await box(800);
JS, $width);
    check($width . ': near the top of the screen it opens below the button', !empty($r['high']['below']) && !empty($r['high']['inside']), json_encode($r));
    check($width . ': near the foot it opens above, all on screen', !empty($r['low']['above']) && !empty($r['low']['inside']), json_encode($r));
}

harness_section('create and reuse');
$r = add_field_run(<<<'JS'
window.__replies.add_field = {error: 0, field_id: 40, field_name: 'Engine size', field_type: 'NUMBER', type_label: 'Number'};
await openPop();
var input = t.$('input', pop());
input.value = 'Engine size';
input.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-type-btn[data-fb-type="NUMBER"]', pop()).click();
await t.wait(700);
r.posts = window.__posts.map(function (p) { return [p.action, p.body, p.csrf]; });
r.last = t.$$('.fb-card[data-fb-form="10"] .fb-row .fb-name b').map(function (b) { return b.textContent; }).pop();
r.editor = t.$('#fb-pane-title') ? t.$('#fb-pane-title').textContent : null;
r.closed = pop().hidden;
window.__posts.length = 0;
await openPop();
r.reuseNow = names();
t.$('.fb-reuse-item[data-fb-reuse="3"]', pop()).click();
await t.wait(700);
r.reusePosts = window.__posts.map(function (p) { return [p.action, p.body]; });
JS);
$post = (array) (($r['posts'] ?? array())[0] ?? array());
pin('create posts add_field with the name and type, with the CSRF token', array('add_field', 's_name=Engine+size&field_type=NUMBER', 't'), array($post[0] ?? null, $post[1] ?? null, $post[2] ?? null));
pin('then it saves the form with the new field last', array('form_set_fields', 'form_id=10&fields=' . rawurlencode('["1","2","40"]')), array(($r['posts'][1][0] ?? null), ($r['posts'][1][1] ?? null)));
pin('the new row is in the form, its editor is open and the popover is closed', array('Engine size', true), array($r['last'] ?? null, $r['closed'] ?? null));
pin('a field just added to the form is no longer offered', array('Spare'), $r['reuseNow'] ?? null);
pin('reusing a field saves the form with it added', array('form_set_fields', 'form_id=10&fields=' . rawurlencode('["1","2","40","3"]')), array(($r['reusePosts'][0][0] ?? null), ($r['reusePosts'][0][1] ?? null)));

harness_section('refusals and keys');
$r = add_field_run(<<<'JS'
await openPop();
t.$('.fb-type-btn[data-fb-type="TEXT"]', pop()).click();
await t.settle();
r.noName = t.$('.fb-pop-error', pop()).hidden ? '' : t.$('.fb-pop-error', pop()).textContent;
r.noNamePosts = window.__posts.length;
window.__replies.add_field = {error: 1, msg: 'Sorry, you already have a field with that name'};
var input = t.$('input', pop());
input.value = 'Spare';
input.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-type-btn[data-fb-type="TEXT"]', pop()).click();
await t.wait(300);
r.taken = t.$('.fb-pop-error', pop()).textContent;
r.stillOpen = !pop().hidden;
r.stillOffered = names();
r.takenPosts = window.__posts.length;
await press('Escape');
r.closedByEsc = pop().hidden;
r.focusBack = document.activeElement.hasAttribute('data-fb-add');
JS);
pin('a type with no name typed posts nothing and asks for one', array('Type a name first.', 0), array($r['noName'] ?? null, $r['noNamePosts'] ?? null));
pin('a taken name shows the server message, keeps the popover open and the match on offer', array('Sorry, you already have a field with that name', true, array('Spare'), 1), array($r['taken'] ?? null, $r['stillOpen'] ?? null, $r['stillOffered'] ?? null, $r['takenPosts'] ?? null));
pin('Escape closes it and returns focus to Add field', array(true, true), array($r['closedByEsc'] ?? null, $r['focusBack'] ?? null));

$r = add_field_run(<<<'JS'
window.__replies.add_field = {error: 0, field_id: 41, field_name: 'Roof', field_type: 'NUMBER', type_label: 'Number'};
var add = t.$('.fb-card[data-fb-form="10"] [data-fb-add]');
add.focus();
await press('Enter');
r.inSearch = document.activeElement.type;
for (var k of 'Roof') { await window.oscPress(k); }
await press('ArrowDown');
r.first = document.activeElement.getAttribute('data-fb-type');
await press('ArrowRight');
r.second = document.activeElement.getAttribute('data-fb-type');
await press('ArrowLeft');
await press('ArrowUp');
r.backToSearch = document.activeElement.type;
await press('ArrowDown');
await press('ArrowRight');
await press('Enter');
await t.wait(700);
r.posts = window.__posts.map(function (p) { return [p.action, p.body]; });
r.live = t.$('#cf-live').textContent;
JS);
pin('type a name, Down, arrows and Enter create the field', array('search', 'search', array('add_field', 's_name=Roof&field_type=' . ($r['second'] ?? '')), 'form_set_fields'), array($r['inSearch'] ?? null, $r['backToSearch'] ?? null, ($r['posts'][0] ?? array()), ($r['posts'][1][0] ?? null)));
check('the grid arrows move between types', ($r['first'] ?? '') !== '' && ($r['second'] ?? '') !== '' && $r['first'] !== $r['second'], json_encode(array($r['first'] ?? null, $r['second'] ?? null)));

harness_section('while creating, and when it fails');
$r = add_field_run(<<<'JS'
window.__replies.add_field = 'hold';
await openPop();
var input = t.$('input', pop());
input.value = 'Engine size';
input.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-type-btn[data-fb-type="NUMBER"]', pop()).click();
await t.settle();
r.busy = t.$$('input, button', pop()).every(function (el) { return el.disabled; });
window.__release({error: 0, field_id: 40, field_name: 'Engine size', field_type: 'NUMBER', type_label: 'Number'});
await t.wait(700);
r.closed = pop().hidden;
r.free = t.$$('input, button', pop()).every(function (el) { return !el.disabled; });
r.posts = window.__posts.map(function (p) { return p.action; });
JS);
pin('the popover is locked while the field is made, then closes and unlocks', array(true, true, true), array($r['busy'] ?? null, $r['closed'] ?? null, $r['free'] ?? null));
pin('the form is saved with it straight after', array('add_field', 'form_set_fields'), $r['posts'] ?? null);

$r = add_field_run(<<<'JS'
window.__replies.add_field = 'reject';
await openPop();
var input = t.$('input', pop());
input.value = 'Engine size';
input.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-type-btn[data-fb-type="NUMBER"]', pop()).click();
await t.wait(300);
r.said = t.$('.fb-pop-error', pop()).hidden ? '' : t.$('.fb-pop-error', pop()).textContent;
r.open = !pop().hidden;
r.free = t.$$('input, button', pop()).every(function (el) { return !el.disabled; });
JS);
$ajaxError = 'The request failed. Check your connection and try again.';
pin('a failed request says so in the popover, which stays open and usable', array($ajaxError, true, true), array($r['said'] ?? null, $r['open'] ?? null, $r['free'] ?? null));

$r = add_field_run(<<<'JS'
window.__replies.add_field = {error: 0, field_id: 40, field_name: 'Engine size', field_type: 'NUMBER', type_label: 'Number'};
window.__replies.form_set_fields = {error: 'The form could not be saved.'};
await openPop();
var input = t.$('input', pop());
input.value = 'Engine size';
input.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-type-btn[data-fb-type="NUMBER"]', pop()).click();
await t.wait(700);
r.rows = t.$$('.fb-card[data-fb-form="10"] .fb-row .fb-name b').map(function (b) { return b.textContent; });
r.editor = !!t.$('form.fb-form');
JS);
pin('when the form cannot be saved the new row goes and no editor opens', array(array('Make', 'Colour'), false), array($r['rows'] ?? null, $r['editor'] ?? null));
pin('and the error is shown', array(array('error', 'The form could not be saved.')), $r['msgs'] ?? null);

$r = add_field_run(<<<'JS'
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="11"]'));
t.$('.fb-card[data-fb-form="11"] .fb-row .fb-open').click();
await t.settle();
var name = t.$('.fb-pane input[name]');
name.value = 'Changed';
name.dispatchEvent(new Event('input', {bubbles: true}));
t.$('.fb-card[data-fb-form="10"] [data-fb-add]').click();
await t.settle();
r.asked = !!t.$('#discardModal[open]');
r.pop = !!pop() && !pop().hidden;
JS);
pin('Add field on another form while an editor has changes asks first and opens no popover', array(true, false), array($r['asked'] ?? null, $r['pop'] ?? null));

harness_section('the preview after a change');
$r = add_field_run(<<<'JS'
window.oscForms.setCurrent(t.$('.fb-card[data-fb-form="10"]'));
t.$('[data-fb-tab="preview"]').click();
await t.settle();
window.__gets.length = 0;
await openPop();
t.$('.fb-reuse-item[data-fb-reuse="3"]', pop()).click();
await t.wait(700);
r.previews = window.__gets.filter(function (g) { return g.action === 'form_preview'; }).map(function (g) { return g.after; });
JS);
pin('the preview loads again once, after the form is saved', array(1), $r['previews'] ?? null);

harness_section('on a phone');
$r = add_field_run(<<<'JS'
await openPop();
var box = pop().getBoundingClientRect();
r.inside = box.left >= 0 && box.right <= window.innerWidth;
var tops = t.$$('.fb-type-btn', pop()).map(function (b) { return Math.round(b.getBoundingClientRect().top); });
r.columns = tops.filter(function (v) { return v === tops[0]; }).length;
r.cut = t.$$('.fb-type-btn span', pop()).filter(function (s) { return s.scrollWidth > s.clientWidth + 1; }).map(function (s) { return s.textContent; });
var input = t.$('input', pop());
input.value = 'zzz';
input.dispatchEvent(new Event('input', {bubbles: true}));
var textLeft = function (el) { return Math.round(el.getBoundingClientRect().left + parseFloat(getComputedStyle(el).paddingLeft) - box.left); };
r.noneInset = textLeft(t.$('.fb-pop-none', pop())) === textLeft(t.$('.fb-pop-title', pop())) && textLeft(t.$('.fb-pop-title', pop())) > 4;
JS, 390);
pin('at 390 the popover fits the width and the grid has three columns', array(true, 3), array($r['inside'] ?? null, $r['columns'] ?? null));
pin('no type label is cut off', array(), $r['cut'] ?? null);
pin('"Nothing matches." starts where the titles start', true, $r['noneInset'] ?? null);

exit(harness_result());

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
 * Manage Widgets in Chrome: a widget order the server refuses goes back to the last saved one,
 * for a move by key and by drag to another section, and a saved order stays.
 *
 * Usage: php tests/unit/admin/widgets-reorder-ui.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';

$admin = api_admin_boot('osc_widgets_reorder_ui');
seed_locale($admin);
test_sign_in_admin(api_admin_seed_admin($admin, 'root'));
osc_set_preference('version', OSCLASS_VERSION);

osc_add_theme_support('widget_locations', array('footer' => array('label' => 'Footer'), 'side' => array('label' => 'Side')));
foreach (array('A', 'B', 'C') as $name) {
    seed_widget($admin, 'footer', $name, '<p>x</p>');
}
seed_widget($admin, 'side', 'D', '<p>x</p>');
$html = html_of(static fn () => osc_current_admin_theme_path('appearance/widgets.php'));

$reading = chrome_page_reading($html, array(), <<<'JS'
(function () {
    var ok = false, sent = [], lists = {};
    window.fetch = function (url) {
        sent.push(/action=(\w+)/.exec(url)[1]);
        var answer = ok;
        return new Promise(function (done) {
            setTimeout(function () { done({ json: function () { return Promise.resolve({ error: answer ? 0 : 1 }); }, text: function () { return Promise.resolve('<textarea></textarea>'); } }); }, 10);
        });
    };
    window.osc.sortable = function (list, options) { lists[list.dataset.location] = { list: list, options: options }; };

    function rows(name) {
        return Array.prototype.map.call(lists[name].list.querySelectorAll('.chip-name'), function (e) { return e.textContent.trim().slice(-1); }).join('');
    }
    function row(name) {
        return Array.prototype.find.call(document.querySelectorAll('.widget-row'), function (r) { return r.querySelector('.chip-name').textContent.trim().slice(-1) === name; });
    }
    function key(name, code) {
        row(name).querySelector('.chip-grip').dispatchEvent(new KeyboardEvent('keydown', { key: code, bubbles: true, cancelable: true }));
    }
    function drag(name, from, to) {
        var item = row(name);
        lists[to].list.insertBefore(item, lists[to].list.firstChild);
        lists[to].options.onAdd({ item: item });
        lists[from].options.onRemove({ item: item });
    }
    function reading() {
        var box = lists.footer.list.closest('.widget-section').querySelector('.widget-reorder-error');
        var out = { footer: rows('footer'), side: rows('side'), sent: sent, error: !box.classList.contains('d-none'),
            count: lists.side.list.closest('.widget-section').querySelector('.widget-count').textContent.trim() };
        sent = [];
        return out;
    }
    function wait() { return new Promise(function (done) { setTimeout(done, 100); }); }

    document.addEventListener('DOMContentLoaded', async function () {
        var out = {};
        key('A', 'End');
        out.moving = reading();
        await wait();
        out.key = reading();
        out.focus = document.activeElement === row('A').querySelector('.chip-grip');

        key('A', 'End');
        key('A', 'Home');
        key('C', 'Home');
        await wait();
        out.several = reading();

        drag('B', 'footer', 'side');
        await wait();
        out.drag = reading();

        ok = true;
        drag('B', 'footer', 'side');
        await wait();
        out.saved = reading();

        ok = false;
        key('C', 'Home');
        await wait();
        out.after = reading();

        function leaving() { return !window.dispatchEvent(new Event('beforeunload', { cancelable: true })); }
        function editing(name) { return row(name).querySelector('textarea') !== null; }
        key('A', 'End');
        row('D').querySelector('.js-widget-edit').click();
        out.leaving = [leaving()];
        out.edit = [row('D').classList.contains('is-editing')];
        await wait();
        out.leaving.push(leaving());
        out.edit.push(editing('D'));
        key('C', 'Home');
        out.edit.push(editing('D'));
        await wait();
        document.getElementById('osc-out').textContent = JSON.stringify(out);
    });
})();
JS);

if ($reading !== null) {
    $state = static fn (string $step): array => array($reading[$step]['footer'] ?? null, $reading[$step]['side'] ?? null);

    harness_section('A move the server refuses');
    pin('the move shows at once', array('BCA', 'D'), $state('moving'));
    pin('by key: the old order comes back', array('ABC', 'D'), $state('key'));
    pin('with the message, and the focus still on the moved widget', array(true, true), array($reading['key']['error'] ?? null, $reading['focus'] ?? null));
    pin('several moves in a row: the old order comes back', array('ABC', 'D'), $state('several'));
    pin('and only the first was sent', array('reorder_widgets_post'), $reading['several']['sent'] ?? null);
    pin('to another section: the widget goes back', array('ABC', 'D'), $state('drag'));
    pin('and the count of that section too', '1 widget', $reading['drag']['count'] ?? null);

    harness_section('A move the server saves');
    pin('stays, sent once', array(array('AC', 'BD'), array('widget_move_post')), array($state('saved'), $reading['saved']['sent'] ?? null));
    pin('and is what a later refused move goes back to', array('AC', 'BD'), $state('after'));

    harness_section('While an order is being saved');
    pin('leaving the page asks first, and not after', array(true, false), $reading['leaving'] ?? null);
    pin('an editor opens when the save is done, and a new move closes it', array(false, true, false), $reading['edit'] ?? null);
}

exit(harness_result());

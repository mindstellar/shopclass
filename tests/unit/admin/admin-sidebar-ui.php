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
 * The admin sidebar in Chrome: sections open and close, the clicked row stays put, one pill marks
 * the current page, the rail collapses, and the phone menu never paints in the page.
 *
 * Usage: php tests/unit/admin/admin-sidebar-ui.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/sidebar-browser.php';

harness_section('markup and styles');
$html = sidebar_menu_html('users', 'users_0');
check('sections are not an accordion', !str_contains($html, 'data-osc-parent'));
pin('a page load opens only the current section', array('users-submenu'), (function () use ($html): array {
    preg_match_all('~<ul class="sidebar-submenu collapse list-unstyled show" id="([^"]+)"~', $html, $m);

    return $m[1];
})());
check('its chevron says it is open', (bool) preg_match('~class="nav-chevron" data-osc-collapse="#users-submenu" aria-expanded="true"~', $html));

harness_section('sections in the expanded menu');
$r = sidebar_run(<<<'JS'
const users = t.row('Users');
const at = t.box(users);
await t.click(t.chevron('Users'));
await t.finish();
r.rowMoved = Math.abs(t.box(users).y - at.y);
r.underPointer = document.elementFromPoint(at.cx, at.cy).closest('.nav-item') === t.item('Users');
r.openAfterUsers = t.$$('.sidebar-submenu.show').map((p) => p.id);
await t.click(t.chevron('Messages'));
await t.finish();
await t.click(t.chevron('Users'));
await t.finish();
r.openAfterClose = t.$$('.sidebar-submenu.show').map((p) => p.id);
r.expanded = ['Listings', 'Users', 'Messages'].map((l) => t.chevron(l).getAttribute('aria-expanded'));

// Panel and chevron: same duration and easing, and the same progress at the same moment.
await t.click(t.chevron('Appearance'));
const panel = t.panel('Appearance'), chev = t.chevron('Appearance');
const pa = panel.getAnimations()[0];
const ca = chev.getAnimations().find((a) => a.transitionProperty === 'transform');
r.panelTiming = pa ? [pa.effect.getTiming().duration, pa.effect.getComputedTiming().easing] : null;
r.chevronTiming = ca ? [ca.effect.getTiming().duration, ca.effect.getComputedTiming().easing] : null;
t.seek(100);
const m = new DOMMatrix(t.css(chev, 'transform'));
const turn = (Math.atan2(m.b, m.a) * 180 / Math.PI + 90) / 90;
r.stepGap = Math.abs(turn - t.box(panel).h / panel.scrollHeight);
await t.finish();

// A second click halfway turns the panel around from where it is.
const pp = t.panel('Plugins');
await t.click(t.chevron('Plugins'));
t.seek(100);
const half = t.box(pp).h;
await t.click(t.chevron('Plugins'));
r.secondClickTaken = t.chevron('Plugins').getAttribute('aria-expanded');
t.seek(0);
r.reverseStart = [half, t.box(pp).h];
await t.finish();
r.reversedShut = [pp.classList.contains('show'), t.box(pp).h];

// Enter and Space on a chevron.
t.chevron('Tools').focus();
await pressKey('Enter'); await t.finish();
r.enter = t.panel('Tools').classList.contains('show');
await pressKey(' '); await t.finish();
r.space = t.panel('Tools').classList.contains('show');
JS);
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    check('the clicked row does not move when its section opens', ($r['rowMoved'] ?? 99) <= 1, 'moved ' . ($r['rowMoved'] ?? '?') . 'px');
    check('the pointer is still on the clicked row', $r['underPointer'] ?? false);
    pin('opening Users leaves Listings open', array('items-submenu', 'users-submenu'), $r['openAfterUsers'] ?? null);
    pin('closing Users leaves the others open', array('items-submenu', 'messages-submenu'), $r['openAfterClose'] ?? null);
    pin('each chevron tells its own state', array('true', 'false', 'true'), $r['expanded'] ?? null);
    pin('the panel takes 200ms on the shared easing', array(200, 'cubic-bezier(0.2, 0, 0, 1)'), $r['panelTiming'] ?? null);
    pin('the chevron takes the same', $r['panelTiming'] ?? 'none', $r['chevronTiming'] ?? null);
    check('chevron and panel are at the same point half way', ($r['stepGap'] ?? 1) < .02, 'gap ' . ($r['stepGap'] ?? '?'));
    pin('a click while it opens is taken', 'false', $r['secondClickTaken'] ?? null);
    check('and the close starts from the height it had reached', isset($r['reverseStart']) && $r['reverseStart'][0] > 0 && abs($r['reverseStart'][0] - $r['reverseStart'][1]) <= 1, json_encode($r['reverseStart'] ?? null));
    pin('it ends shut', array(false, 0), $r['reversedShut'] ?? null);
    check('Enter on a chevron opens its section', $r['enter'] ?? false);
    check('Space closes it again', ($r['space'] ?? true) === false);
}

harness_section('states');
$r = sidebar_run(<<<'JS'
const dash = t.row('Dashboard');
const a = t.box(dash.querySelector('a'));
await mouseMove(a.x + 40, a.cy);
await t.finish();
const icon = dash.querySelector('a > i');
await mouseDown();
await t.finish();
await mouseMove(900, 500);
await mouseUp();
await t.finish();

const add = t.$('#items_1');
const b = t.box(add);
await mouseMove(b.x + 50, b.cy);
await t.finish();
const cur = t.$('#items_0');
const c = t.box(cur);
await mouseMove(c.x + 50, c.cy);
await t.finish();
await mouseMove(900, 500);
await t.finish();

const listings = t.row('Listings');
r.sectionRow = [t.css(listings, 'background-color'), t.css(listings.querySelector('a'), 'font-weight'), t.css(listings.querySelector('a'), 'color') === t.token(listings, '--osc-sidebar-accent', 'color')];
r.pills = t.$$('#dashboard-menu div.nav-link, #dashboard-menu .sidebar-submenu a').filter((el) => t.css(el, 'background-color') !== 'rgba(0, 0, 0, 0)').map((el) => el.textContent.trim());

t.$('#osc_toolbar_home').focus();
await pressKey('Tab');
r.focusRow = [document.activeElement.closest('.nav-link') === dash, t.css(dash, 'outline-style'), t.css(dash, 'outline-width'), t.css(dash.querySelector('a'), 'outline-style')];

// A click marks the link current at once; the page it left lets go.
document.addEventListener('click', (e) => e.preventDefault());
t.chevron('Users').click();
await t.finish();
await t.click(t.$('#users_1'));
await mouseMove(900, 500);
await t.finish();
r.going = t.$$('#dashboard-menu div.nav-link, #dashboard-menu .sidebar-submenu a').filter((el) => t.css(el, 'background-color') !== 'rgba(0, 0, 0, 0)').map((el) => el.textContent.trim());
r.leftGoing = [t.css(listings.querySelector('a'), 'font-weight'), t.css(t.$('#items_0'), 'font-weight')];
JS);
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('the open section keeps bronze ink and weight with no fill', array('rgba(0, 0, 0, 0)', '600', true), $r['sectionRow'] ?? null);
    pin('one pill, on the current page', array('Manage listings'), $r['pills'] ?? null);
    pin('the focus ring is on the row, 2px, not on the link', array(true, 'solid', '2px', 'none'), $r['focusRow'] ?? null);
    pin('a clicked link is the one pill at once', array('Add user'), $r['going'] ?? null);
    pin('and the page it left lets go', array('500', '500'), $r['leftGoing'] ?? null);
}

harness_section('the rail');
$r = sidebar_run(<<<'JS'
const icons = () => t.$$('#dashboard-menu > .nav-item > .nav-link a > i, .sidebar-brand > i, .sidebar-collapse-toggle > i').map((i) => t.box(i).cx);
const drift = (from) => Math.max(...icons().map((x, i) => Math.abs(x - from[i])));
const start = icons();
const users = t.row('Users');
const usersY = t.box(users).y;
const listings = t.panel('Listings');
const full = t.box(listings).h;
t.$('#oscSidebarToggle').click();
r.during = document.documentElement.getAttribute('data-osc-sidebar');
const seen = [];
for (const ms of [0, 16, 50, 100, 150, 199]) {
    t.seek(ms);
    seen.push(drift(start));
    if (ms === 100) { r.midPanel = [t.box(listings).h, full]; r.midRow = [t.box(users).y, usersY]; }
}
r.collapseDrift = Math.max(...seen);
await t.finish();
r.after = document.documentElement.getAttribute('data-osc-sidebar');
r.railWidth = t.box(t.$('.dashboard-sidebar')).w;
r.finalDrift = drift(start);
const icon = t.row('Dashboard').querySelector('a > i');
r.iconCentre = t.box(icon).cx;

r.pills = t.$$('#dashboard-menu div.nav-link').filter((el) => t.css(el, 'background-color') !== 'rgba(0, 0, 0, 0)').map((el) => el.textContent.trim());

// Flyouts: moving to the next row hides the last one at once.
const u = t.box(t.row('Users')), m = t.box(t.row('Messages'));
await mouseMove(u.cx, u.cy); await t.finish();
r.flyOpen = t.css(t.panel('Users'), 'opacity');
await mouseMove(m.cx, m.cy);
r.flyPrev = [t.css(t.panel('Users'), 'opacity'), t.css(t.panel('Users'), 'visibility')];
await mouseMove(900, 500); await t.finish();

// Expand, turn around half way, expand again: the icons never move.
t.$('#oscSidebarToggle').click();
t.seek(100);
t.$('#oscSidebarToggle').click();
r.turned = document.documentElement.getAttribute('data-osc-sidebar');
t.seek(50);
r.turnDrift = drift(start);
await t.finish();
r.turnedEnd = document.documentElement.getAttribute('data-osc-sidebar');
t.$('#oscSidebarToggle').click();
for (const ms of [0, 50, 100, 150]) { t.seek(ms); seen.push(drift(start)); }
r.expandDrift = Math.max(...seen);
await t.finish();
r.back = [document.documentElement.getAttribute('data-osc-sidebar'), Math.round(t.box(listings).h) === Math.round(full)];
r.saved = window.saved.map((url) => url.replace(/^.*[?&]action=save_sidebar_state&.*?(&state=\w+)$/, '$1'));
JS);
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('while the width moves the state is collapsing', 'collapsing', $r['during'] ?? null);
    check('no icon moves while the rail collapses', ($r['collapseDrift'] ?? 99) <= 1, 'moved ' . ($r['collapseDrift'] ?? '?') . 'px');
    pin('then it is collapsed', 'collapsed', $r['after'] ?? null);
    pin('the rail is 4rem', 56.0, (float) ($r['railWidth'] ?? 0));
    check('and the icons ended where they started', ($r['finalDrift'] ?? 99) <= 1);
    check('the icon column is on the rail centre', abs(($r['iconCentre'] ?? 0) - 28) <= 1, (string) ($r['iconCentre'] ?? ''));
    check('an open panel shrinks with the width, not at once', isset($r['midPanel']) && $r['midPanel'][0] > 0 && $r['midPanel'][0] < $r['midPanel'][1], json_encode($r['midPanel'] ?? null));
    check('rows below it move with it', isset($r['midRow']) && $r['midRow'][0] < $r['midRow'][1] && $r['midRow'][0] > $r['midRow'][1] - ($r['midPanel'][1] ?? 0), json_encode($r['midRow'] ?? null));
    pin('on the rail the section row carries the pill', array('Listings'), $r['pills'] ?? null);
    pin('a flyout opens on hover', '1', $r['flyOpen'] ?? null);
    pin('the last flyout is gone the moment the next row is entered', array('0', 'hidden'), $r['flyPrev'] ?? null);
    pin('a second click turns the rail around', 'collapsing', $r['turned'] ?? null);
    check('and the icons hold through the turn', ($r['turnDrift'] ?? 99) <= 1);
    pin('it ends collapsed', 'collapsed', $r['turnedEnd'] ?? null);
    check('no icon moves while the rail expands', ($r['expandDrift'] ?? 99) <= 1, 'moved ' . ($r['expandDrift'] ?? '?') . 'px');
    pin('expanded again, with the open panel back at full height', array('expanded', true), $r['back'] ?? null);
    pin('each click saves the state it leads to', array('&state=collapsed', '&state=expanded', '&state=collapsed', '&state=expanded'), $r['saved'] ?? null);
}

harness_section('reduced motion');
$r = sidebar_run(<<<'JS'
const p = t.panel('Users');
t.chevron('Users').click();
r.panel = [p.getAnimations().length, Math.round(t.box(p).h) === p.scrollHeight && p.scrollHeight > 0];
t.$('#oscSidebarToggle').click();
r.rail = [document.documentElement.getAttribute('data-osc-sidebar'), t.$('.dashboard-sidebar').getAnimations().length, Math.round(t.box(t.$('.dashboard-sidebar')).w)];
JS, array('reduce' => true));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('a section opens at once, no animation', array(0, true), $r['panel'] ?? null);
    pin('the rail collapses at once', array('collapsed', 0, 56), $r['rail'] ?? null);
}

harness_section('live motion preference');
$r = sidebar_run(<<<'JS'
const nav = t.$('.dashboard-sidebar');
const panel = document.createElement('div');
panel.className = 'collapse';
panel.innerHTML = '<p>Section</p>';
document.body.appendChild(panel);
osc.collapse.show(panel);
t.$('#oscSidebarToggle').click();
t.seek(45);
r.started = [panel.getAnimations().length, document.documentElement.dataset.oscSidebar];
await reduceMotion(true);
await t.frame();
r.ended = [panel.getAnimations().length, panel.style.overflow, panel.classList.contains('show'), document.documentElement.dataset.oscSidebar];
JS);
if ($r !== null) {
    pin('a disclosure and the rail start moving', array(1, 'collapsing'), $r['started'] ?? null);
    pin('turning on reduced motion finishes both', array(0, '', true, 'collapsed'), $r['ended'] ?? null);
}

harness_section('drawer completion');
$r = sidebar_run(<<<'JS'
const nav = t.$('#sidebar-wrapper');
const opener = t.$('#header .navbar-toggler');
const events = [];
for (const name of ['shown', 'hidden']) {
    nav.addEventListener('osc:offcanvas:' + name, () => events.push(name));
}
await t.frame();
void nav.offsetWidth;
opener.click();
t.seek(40);
r.opening = nav.classList.contains('showing');
osc.offcanvas.hide(nav);
await t.finish();
r.reversed = [events.slice(), osc.offcanvas.isOpen(nav)];
const rules = document.createElement('style');
rules.textContent = '@media (prefers-reduced-motion: no-preference) { #sidebar-wrapper, #slide { transition-duration: 440ms; } }';
document.head.appendChild(rules);
document.body.insertAdjacentHTML('beforeend', '<div id="slide" class="osc-drawer" hidden><button>Child</button></div><div id="shade" hidden></div>');
const drawer = t.$('#slide');
const panel = oscDrawer({drawer, backdrop: t.$('#shade'), empty: false});
panel.open(opener);
await t.finish();
panel.close();
opener.click();
t.seek(35);
drawer.firstChild.dispatchEvent(new TransitionEvent('transitionend', { bubbles: true, propertyName: 'transform' }));
r.child = drawer.hidden;
await t.wait(450);
r.paused = [drawer.hidden, nav.classList.contains('showing')];
await t.finish();
r.done = [drawer.hidden, nav.classList.contains('show')];
osc.offcanvas.hide(nav);
t.seek(40);
await reduceMotion(true);
await t.frame();
r.closed = [osc.offcanvas.isOpen(nav), document.activeElement === opener, !!t.$('.offcanvas-backdrop')];
panel.open(opener);
panel.close();
r.still = drawer.hidden;
JS, array('width' => 390, 'height' => 844));
if ($r !== null) {
    pin('no drawer errors', array(), $r['errors'] ?? null);
    pin('the reversal begins while opening', true, $r['opening'] ?? null);
    pin('closing during opening never announces an open menu', array(array('hidden'), false), $r['reversed'] ?? null);
    pin('a child transition cannot close the drawer', false, $r['child'] ?? null);
    pin('both drawers wait for their own slide', array(false, true), $r['paused'] ?? null);
    pin('both settle when the slide ends', array(true, true), $r['done'] ?? null);
    pin('reduced motion closes the menu and restores focus', array(false, true, false), $r['closed'] ?? null);
    pin('a stationary drawer closes immediately', true, $r['still'] ?? null);
}

harness_section('tabs in reading order');
$r = sidebar_run(<<<'JS'
const group = document.createElement('div');
group.className = 'osc-tab';
group.innerHTML = '<ul>' + [0, 1, 2].map(i => '<li><a href="#part' + i + '">' + i + '</a></li>').join('') + '</ul>'
    + [0, 1, 2].map(i => '<div id="part' + i + '">Panel ' + i + '</div>').join('');
document.body.appendChild(group);
oscInitTabs(document);
const tabs = t.$$('[role="tab"]', group);
for (const dir of ['ltr', 'rtl']) {
    group.dir = dir;
    tabs[0].focus();
    r[dir] = [];
    for (const key of ['ArrowRight', 'Home', 'ArrowLeft', 'End']) {
        await pressKey(key);
        const i = tabs.indexOf(document.activeElement);
        const ok = tabs.every((tab, k) => tab.tabIndex === (k === i ? 0 : -1)
            && tab.getAttribute('aria-selected') === String(k === i) && t.$('#part' + k).hidden === (k !== i));
        r[dir].push(ok ? i : -1);
    }
}
JS);
if ($r !== null) {
    pin('tabs, focus and panels agree left to right', array(1, 0, 2, 2), $r['ltr'] ?? null);
    pin('tabs, focus and panels agree right to left', array(2, 0, 1, 2), $r['rtl'] ?? null);
}

harness_section('phone');
$r = sidebar_run(<<<'JS'
const nav = t.$('#sidebar-wrapper');
r.first = [t.css(nav, 'visibility'), t.css(nav, 'position'), Math.round(t.box(t.$('#content-render')).w)];
JS, array('width' => 390, 'height' => 844, 'nojs' => true));
if ($r !== null) {
    pin('before the script runs the menu is not in the page and the content has the full width', array('hidden', 'fixed', 390), $r['first'] ?? null);
}
$r = sidebar_run(<<<'JS'
const nav = t.$('#sidebar-wrapper');
r.drawer = [nav.classList.contains('offcanvas'), t.css(nav, 'transition-duration'), t.css(nav, 'transition-timing-function')];
t.$('#header .navbar-toggler').click();
await t.wait(30);
await t.finish();
for (let i = 0; i < 20 && !nav.classList.contains('show'); i++) { await t.wait(25); }
r.open = [nav.classList.contains('show'), Math.round(t.box(nav).x), t.css(nav, 'visibility')];
const row = t.row('Users'), chev = t.chevron('Users');
r.targets = [Math.round(t.box(row).h), Math.round(t.box(chev).w), Math.round(t.box(chev).h), Math.round(t.box(t.$('#items_1')).h)];
JS, array('width' => 390, 'height' => 844));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('the drawer slides on the shared duration and easing', array(true, '0.2s', 'cubic-bezier(0.2, 0, 0, 1)'), $r['drawer'] ?? null);
    pin('it opens in view', array(true, 0, 'visible'), $r['open'] ?? null);
    pin('rows, chevrons and submenu links are 44px', array(44, 44, 44, 44), $r['targets'] ?? null);
}

harness_section('a tap while the phone menu slides in');
$r = sidebar_run(<<<'JS'
const nav = t.$('#sidebar-wrapper'), toggler = t.$('#header .navbar-toggler');
const closed = async () => { for (let i = 0; i < 40 && osc.offcanvas.isOpen(nav); i++) { await t.wait(25); } return !osc.offcanvas.isOpen(nav); };
await t.frame();
void nav.offsetWidth;
toggler.click();
t.$('.offcanvas-backdrop').click();
r.early = osc.offcanvas.isOpen(nav) && !nav.classList.contains('hiding');
for (let i = 0; i < 40 && !nav.classList.contains('show'); i++) { await t.wait(25); }
t.$('.offcanvas-backdrop')?.click();
r.closed = await closed();
toggler.click();
await pressKey('Escape');
r.escape = await closed();
JS, array('width' => 390, 'height' => 844));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    check('the backdrop ignores it', $r['early'] ?? false);
    pin('the backdrop closes the open menu, and Escape a moving one', array(true, true), array($r['closed'] ?? null, $r['escape'] ?? null));
}

harness_section('the first tap on a touch screen');
$r = sidebar_run(<<<'JS'
const scroller = t.$('.sidebar-scroll'), bar = t.$('.ghost-scrollbar');
r.device = [matchMedia('(hover: hover)').matches, scroller.scrollHeight > scroller.clientHeight + 1];
document.addEventListener('click', (e) => e.preventDefault());
const seen = [];
['mouseover', 'mousemove', 'click'].forEach((type) => document.addEventListener(type, (e) => {
    seen.push([type, e.target.closest('.nav-item') === t.item('Dashboard'), bar.classList.contains('is-active')]);
}, true));
const link = t.box(t.row('Dashboard').querySelector('a'));
await tap(link.x + 40, link.cy);
await t.wait(50);
r.seen = seen.slice();
t.chevron('Users').click();
await t.finish();
r.section = [t.panel('Users').classList.contains('show'), bar.classList.contains('is-active')];
JS, array('width' => 1180, 'height' => 420, 'touch' => true));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('the device cannot hover and the menu scrolls', array(false, true), $r['device'] ?? null);
    pin('a tap reaches the link and shows no scrollbar on the way', array(array('mouseover', true, false), array('mousemove', true, false), array('click', true, false)), $r['seen'] ?? null);
    pin('a section opens, with no overlay bar', array(true, false), $r['section'] ?? null);
}

harness_section('the overlay scrollbar with a mouse');
$r = sidebar_run(<<<'JS'
const scroller = t.$('.sidebar-scroll'), bar = t.$('.ghost-scrollbar'), thumb = t.$('.ghost-scrollbar-thumb');
await mouseMove(900, 300);
r.idle = bar.classList.contains('is-active');
const row = t.box(t.row('Dashboard'));
await mouseMove(row.cx, row.cy);
r.enter = bar.classList.contains('is-active');
const b = t.box(thumb), from = scroller.scrollTop;
await mouseMove(b.cx, b.cy); await mouseDown(); await mouseMove(b.cx, b.cy + 40); await mouseUp();
r.dragged = scroller.scrollTop > from;
await mouseMove(900, 300);
await t.wait(1200);
r.faded = !bar.classList.contains('is-active');
JS, array('height' => 420));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('it shows on hover, drags and fades', array(false, true, true, true), array($r['idle'] ?? null, $r['enter'] ?? null, $r['dragged'] ?? null, $r['faded'] ?? null));
}

harness_section('right to left');
$r = sidebar_run(<<<'JS'
const nav = t.$('.dashboard-sidebar');
const inside = (outer) => t.$$('#dashboard-menu > .nav-item > .nav-link').every((row) => { const b = t.box(row); return b.x >= outer.x - .5 && b.x + b.w <= outer.x + outer.w + .5; });
const open = t.box(nav);
r.open = [Math.round(open.x + open.w), inside(open)];
t.$('#oscSidebarToggle').click();
await t.finish();
const rail = t.box(nav);
r.rail = [Math.round(rail.x + rail.w), Math.round(rail.w), inside(rail), Math.round(t.box(t.row('Dashboard').querySelector('a > i')).cx - rail.x)];
const u = t.box(t.row('Users'));
await mouseMove(u.cx, u.cy); await t.finish();
const fly = t.box(t.panel('Users'));
r.flyout = fly.x + fly.w <= u.x;
JS, array('rtl' => true));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('nothing thrown', null, $r['thrown'] ?? null);
    pin('the menu sits on the right edge with every row inside it', array(1440, true), $r['open'] ?? null);
    pin('the rail too, 4rem wide, icons on its centre', array(1440, 56, true, 28), $r['rail'] ?? null);
    check('a flyout opens to the left of its row', $r['flyout'] ?? false);
}
$r = sidebar_run(<<<'JS'
const nav = t.$('#sidebar-wrapper');
t.$('#header .navbar-toggler').click();
await t.wait(30);
await t.finish();
for (let i = 0; i < 20 && !nav.classList.contains('show'); i++) { await t.wait(25); }
const b = t.box(nav);
r.drawer = [nav.classList.contains('show'), Math.round(b.x + b.w)];
JS, array('width' => 390, 'height' => 844, 'rtl' => true));
if ($r !== null) {
    pin('no script errors', array(), $r['errors'] ?? null);
    pin('on a phone the menu opens from the right', array(true, 390), $r['drawer'] ?? null);
}

harness_section('a full top bar stays on the screen');
$tools = '';
foreach (array('ShopClass 7.3.0 is available', 'New comments', 'Spam', 'Theme updates', 'Plugin updates', 'Language updates') as $label) {
    $tools .= '<li class="nav-item"><a class="nav-link action-btn"><i class="bi bi-plug"></i><span class="toolbar-label">' . $label . '</span><i class="circle circle-green">16</i></a></li>';
}
$tools .= '<li class="nav-item"><a class="nav-link action-btn" id="no-icon"><span class="toolbar-label">Text</span></a></li>';
$crumb = '<nav class="admin-breadcrumb"><ol><li class="admin-breadcrumb-section"><a href="#">Listings</a></li>'
    . '<li class="admin-breadcrumb-page" aria-current="page">' . str_repeat('A long page name ', 8) . '</li></ol></nav>';
$bar = json_encode(array(sidebar_header_html(), $crumb, $tools));
foreach (array(320 => false, 390 => false, 768 => false, 992 => false, 1100 => false, 1280 => false, 1500 => false, 1799 => false, 1800 => true) as $width => $labels) {
    $r = sidebar_run('const [html, crumb, tools] = ' . $bar . ';' . <<<'JS'
const list = new DOMParser().parseFromString(html, 'text/html').querySelector('#header .admin-topbar-tools');
list.querySelector('.admin-topbar-divider').insertAdjacentHTML('beforebegin', tools);
t.$('#header').insertAdjacentHTML('beforeend', crumb);
t.$('#header').append(list);
await t.frame();
r.wide = document.documentElement.scrollWidth - document.documentElement.clientWidth;
const b = t.box(t.$('#userDropdown'));
r.account = b.w > 0 && b.x >= 0 && b.x + b.w <= document.documentElement.clientWidth;
r.labels = t.box(t.$('.toolbar-label')).w > 1;
r.noIcon = t.box(t.$('#no-icon .toolbar-label')).w > 1;
r.height = t.box(t.$('#header')).h;
r.crumb = t.box(t.$('.admin-breadcrumb')).w;
JS, array('width' => $width));
    if ($r !== null) {
        pin("at $width: the page is not wider, the account menu is on it, labels " . ($labels ? 'shown' : 'hidden'), array(0, true, $labels, null), array($r['wide'] ?? null, $r['account'] ?? null, $r['labels'] ?? null, $r['thrown'] ?? null));
        check("at $width: a tool with no icon keeps its text", $r['noIcon'] ?? false);
        if ($width >= 768) {
            check("at $width: one line, with room for the breadcrumb", ($r['height'] ?? 99) <= 60 && ($r['crumb'] ?? 0) >= 40, json_encode($r));
        }
    }
}

exit(harness_result());

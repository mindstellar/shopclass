// Runs the real oc-admin/themes/modern/js/market.js on a fake page: opening a card's Details dialog fills the Requires row with the required plugins.
// Use: node tests/js/market-detail-requires-js.test.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('../..', import.meta.url));
// Runs: the whole of market.js, in a function with a fake page.
const src = readFileSync(root + 'oc-admin/themes/modern/js/market.js', 'utf8');

/** An element that answers every query with one element per selector, so the script finds what it asks for. */
function element(attrs = {}) {
  const found = {};
  const el = {
    attrs: { ...attrs }, textContent: '', innerHTML: '', hidden: true, children: [], listeners: {},
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    addEventListener(t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); },
    querySelector(sel) { return (found[sel] = found[sel] || element()); },
    querySelectorAll() { return []; },
    appendChild(c) { this.children.push(c); return c; },
    cloneNode() { return element(); },
    matches: () => true,
    classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
    style: {},
  };
  return el;
}

function open(detail, version) {
  const dialog = element();
  dialog.showModal = () => {};
  const app = element({
    'data-refresh-url': 'https://x.test/?action=market_refresh&type=plugin',
    'data-i18n': '{}',
  });
  const card = element({ 'data-market-item': JSON.stringify({ slug: 'cart', version }) });
  card.querySelector = () => null;
  card.matches = () => true;
  const trigger = element();
  trigger.closest = () => card;
  app.querySelector = (sel) => (sel === '.market-grid' ? null : element());
  const document = {
    readyState: 'complete',
    addEventListener() {},
    createElement: () => element(),
    getElementById: (id) => (id === 'marketDetailDialog' ? dialog : null),
    querySelector: () => null,
    querySelectorAll: (sel) => (sel === '.market-app' ? [app] : []),
    activeElement: null,
  };
  const window = { localStorage: { getItem: () => null, setItem() {} }, CSS: { escape: (v) => v } };
  const osc = { postJson: () => Promise.resolve({ ok: true, detail }) };
  new Function('document', 'window', 'CSS', 'getComputedStyle', 'osc', src)(document, window, window.CSS, () => ({}), osc);
  app.listeners.click.forEach((fn) => fn({ target: { closest: () => trigger }, preventDefault() {} }));
  return {
    requires: dialog.querySelector('.market-detail-requires'),
    row: dialog.querySelector('.market-detail-requires-row'),
  };
}

const tick = () => new Promise((r) => setTimeout(r, 0));

let page = open({
  versions: [{ version: '1.0', requires: '7.1', requires_php: '8.2' }],
  requires_plugins: [{ name: 'Tax', constraint: '^0.2.0' }, { name: 'Cart', constraint: '' }],
}, '1.0');
await tick();
assert.equal(page.requires.textContent, 'Shopclass 7.1 or newer · PHP 8.2 or newer · Tax ^0.2.0 · Cart');
assert.equal(page.row.hidden, false);

page = open({ versions: [], requires_plugins: [{ name: 'Tax', constraint: '' }] }, '');
await tick();
assert.equal(page.requires.textContent, 'Tax');
assert.equal(page.row.hidden, false);

page = open({ versions: [], requires_plugins: [] }, '');
await tick();
assert.equal(page.requires.textContent, '');
assert.equal(page.row.hidden, true, 'nothing required hides the row');
console.log('market-detail-requires-js: ok');

// Runs oc-includes/assets/osclass/order-actions.js against a stub DOM. Use: node tests/js/order-actions-js.test.mjs
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

// Runs: the whole file in a vm below.
const code = readFileSync(new URL('../../oc-includes/assets/osclass/order-actions.js', import.meta.url), 'utf8');

class El {
  constructor(tag, attrs = {}) {
    this.tagName = tag.toUpperCase();
    this.attrs = { ...attrs };
    this.children = [];
    this.parentNode = null;
    this.textContent = '';
    this.disabled = false;
    this.hidden = false;
    this.isConnected = true;
    this.listeners = {};
    this.className = attrs.class || '';
  }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  removeAttribute(k) { delete this.attrs[k]; }
  add(c) { c.parentNode = this; this.children.push(c); return c; }
  remove() { if (this.parentNode) this.parentNode.children.splice(this.parentNode.children.indexOf(this), 1); this.parentNode = null; this.isConnected = false; }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  dispatchEvent(e) { (this.listeners[e.type] || []).forEach((f) => f(e)); return true; }
  matchOne(sel) {
    const m = sel.trim().match(/^(\w+)?(\.[\w-]+)?(?:\[([\w-]+)(?:="([^"]*)")?\])?$/);
    if (!m) return false;
    if (m[1] && this.tagName !== m[1].toUpperCase()) return false;
    if (m[2] && !this.className.split(' ').includes(m[2].slice(1))) return false;
    if (m[3] && !(m[3] in this.attrs)) return false;
    if (m[4] !== undefined && this.attrs[m[3]] !== m[4]) return false;
    return true;
  }
  match(sel) { return sel.split(',').some((s) => this.matchOne(s)); }
  closest(sel) { for (let n = this; n; n = n.parentNode) if (n.match(sel)) return n; return null; }
  querySelectorAll(sel) { return this.all().filter((e) => e.match(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}

function boot({ api = true, guest = false, status = 200, json = { next: { kind: 'html', payload: '<b>x</b>' } }, search = '' } = {}) {
  const root = new El('body');
  if (api) root.add(new El('meta', { name: 'shopclass-api', content: JSON.stringify({ url: 'https://s.test/api/v1/', token: 'tok', header: 'X-Tok' }) }));
  const list = root.add(new El('div', { 'data-orders': '', 'data-t-cancelled': 'Cancelled!', ...(guest ? { 'data-guest-key': 'KEY' } : {}) }));
  const card = list.add(new El('div', { 'data-order': '', 'data-status': 'pending' }));
  const pill = card.add(new El('span', { 'data-status-pill': '' }));
  const label = pill.add(new El('span'));
  label.textContent = 'Pending';
  card.add(new El('div', { 'data-track': '' }));
  card.add(new El('div', { 'data-address': '' }));
  const intent = card.add(new El('div', { 'data-pay-intent': '' }));
  intent.hidden = true;
  const payBtn = card.add(new El('button', { 'data-pay-order': '7' }));
  const cancelBtn = card.add(new El('button', { 'data-cancel-order': '7', 'data-confirm': 'Sure?' }));
  const cancelLabel = cancelBtn.add(new El('span'));
  cancelLabel.textContent = 'Cancel';
  const form = new El('form', { 'data-guest-post': '' });
  form.elements = { action: { value: '' } };
  form.submitted = 0;
  form.submit = () => { form.submitted++; };
  root.add(form);
  const calls = [];
  const toasts = [];
  const nav = [];
  const timers = [];
  const doc = root;
  doc.dispatchEvent = (e) => { if (e.type === 'osc:toast') toasts.push(e.detail); (doc.listeners[e.type] || []).forEach((f) => f(e)); return true; };
  doc.createElement = (t) => new El(t);
  const ctx = {
    document: doc,
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init && init.detail; } },
    location: { href: 'https://s.test/order?key=1' + search, assign: (u) => nav.push(u) },
    history: { replaceState() {} },
    URL, Promise, JSON, Array, String, RegExp, Error,
    setTimeout: (f, ms) => { timers.push({ f, ms }); return timers.length; },
    fetch: (url, init) => { calls.push({ url, init }); return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(json) }); },
  };
  vm.runInNewContext(code, ctx);
  const click = (el) => { let prevented = false; doc.dispatchEvent({ type: 'click', target: el, preventDefault() { prevented = true; } }); return prevented; };
  return { root, card, pill, label, payBtn, cancelBtn, cancelLabel, intent, form, calls, toasts, nav, timers, click };
}
const tick = () => new Promise((r) => setTimeout(r, 0));

// A buyer's pay posts to account/orders with the API token and no body.
{
  const t = boot();
  t.click(t.payBtn);
  await tick();
  assert.equal(t.calls[0].url, 'https://s.test/api/v1/account/orders/7/pay');
  assert.equal(t.calls[0].init.headers['X-Tok'], 'tok');
  assert.equal(t.calls[0].init.body, undefined);
  assert.equal(t.intent.innerHTML, '<b>x</b>');
  assert.equal(t.intent.hidden, false);
}

// A guest's pay posts to guest/orders with the key in the body.
{
  const t = boot({ guest: true });
  t.click(t.payBtn);
  await tick();
  assert.equal(t.calls[0].url, 'https://s.test/api/v1/guest/orders/7/pay');
  assert.deepEqual(JSON.parse(t.calls[0].init.body), { key: 'KEY' });
}

// A 403 (API off) sends a guest's pay and cancel through the page's web post; a buyer gets a toast.
{
  const t = boot({ guest: true, status: 403 });
  t.click(t.payBtn);
  await tick();
  assert.equal(t.form.submitted, 1);
  assert.equal(t.form.elements.action.value, 'guest_pay');
  t.click(t.cancelBtn);
  t.click(t.cancelBtn);
  await tick();
  assert.equal(t.form.submitted, 2);
  assert.equal(t.form.elements.action.value, 'guest_cancel');
  const b = boot({ status: 403 });
  b.click(b.payBtn);
  await tick();
  assert.equal(b.form.submitted, 0);
  assert.equal(b.toasts.length, 1);
  assert.equal(b.payBtn.disabled, false);
}

// Cancel needs two presses and disarms after the timeout.
{
  const t = boot();
  t.click(t.cancelBtn);
  assert.equal(t.calls.length, 0);
  assert.equal(t.cancelLabel.textContent, 'Sure?');
  assert.ok(t.cancelBtn.hasAttribute('data-armed'));
  t.timers[0].f();
  assert.equal(t.cancelLabel.textContent, 'Cancel');
  assert.ok(!t.cancelBtn.hasAttribute('data-armed'));
  t.click(t.cancelBtn);
  t.click(t.cancelBtn);
  await tick();
  assert.equal(t.calls.length, 1);
  assert.equal(t.calls[0].url, 'https://s.test/api/v1/account/orders/7/cancel');
}

// A cancelled card loses its actions, tracker and address, and its pill says Cancelled.
{
  const t = boot();
  t.click(t.cancelBtn);
  t.click(t.cancelBtn);
  await tick();
  assert.equal(t.card.getAttribute('data-status'), 'cancelled');
  assert.equal(t.label.textContent, 'Cancelled!');
  assert.equal(t.card.querySelector('[data-pay-order]'), null);
  assert.equal(t.card.querySelector('[data-cancel-order]'), null);
  assert.equal(t.card.querySelector('[data-address]'), null);
  assert.equal(t.card.querySelector('[data-track]'), null);
  assert.equal(t.toasts.at(-1).type, 'success');
}

// A failed cancel re-arms nothing and says so.
{
  const t = boot({ status: 409 });
  t.click(t.cancelBtn);
  t.click(t.cancelBtn);
  await tick();
  assert.equal(t.card.getAttribute('data-status'), 'pending');
  assert.equal(t.cancelBtn.disabled, false);
  assert.equal(t.cancelLabel.textContent, 'Cancel');
  assert.equal(t.toasts.at(-1).type, 'error');
}

// A gateway redirect is followed; a non-web scheme is refused.
{
  const ok = boot({ json: { next: { kind: 'redirect', payload: 'https://pay.test/s/1' } } });
  ok.click(ok.payBtn);
  await tick();
  assert.deepEqual(ok.nav, ['https://pay.test/s/1']);
  for (const bad of ['javascript:alert(1)', 'data:text/html,x', '']) {
    const t = boot({ json: { next: { kind: 'redirect', payload: bad } } });
    t.click(t.payBtn);
    await tick();
    assert.deepEqual(t.nav, []);
    assert.equal(t.toasts.length, 1);
    assert.equal(t.payBtn.disabled, false);
  }
}

// No API config: pay says so and posts nothing.
{
  const t = boot({ api: false });
  t.click(t.payBtn);
  await tick();
  assert.equal(t.calls.length, 0);
  assert.equal(t.toasts.length, 1);
}

console.log('order-actions-js: ok');

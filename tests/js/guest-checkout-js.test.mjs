// Runs oc-includes/assets/osclass/guest-checkout.js in a vm against a stub DOM and a stub fetch.
// Use: node --test tests/js/guest-checkout-js.test.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import test from 'node:test';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('../..', import.meta.url));
// Runs: the whole file in a vm below.
const code = readFileSync(root + 'oc-includes/assets/osclass/guest-checkout.js', 'utf8');

/* One compound selector: tag, [attr] and [attr="value"]. */
const compound = (sel) => {
  const out = { tag: '', attrs: [] };
  const re = /(^[a-z]+)|\[([\w-]+)(?:="([^"]*)")?\]/gi;
  let m;
  while ((m = re.exec(sel))) {
    if (m[1]) out.tag = m[1].toUpperCase();
    else out.attrs.push([m[2], m[3]]);
  }
  return out;
};

class El {
  constructor(tag, attrs = {}) {
    this.tagName = tag.toUpperCase();
    this.attrs = {};
    this.children = [];
    this.parentNode = null;
    this.listeners = {};
    this.value = '';
    this.name = '';
    this.checked = false;
    this.disabled = false;
    this.hidden = false;
    this.className = '';
    this._text = '';
    this.focused = false;
    Object.entries(attrs).forEach(([k, v]) => this.setAttribute(k, v));
  }
  setAttribute(k, v) {
    this.attrs[k] = String(v);
    if (k === 'name') this.name = String(v);
    if (k === 'value') this.value = String(v);
    if (k === 'hidden') this.hidden = true;
  }
  getAttribute(k) {
    if (k === 'value' && this.tagName === 'INPUT') return this.value;
    return k in this.attrs ? this.attrs[k] : null;
  }
  hasAttribute(k) { return k in this.attrs || (k === 'hidden' && this.hidden); }
  removeAttribute(k) { delete this.attrs[k]; }
  get textContent() { return this.children.length ? this.children.map((c) => c.textContent).join('') : this._text; }
  set textContent(t) { this.children = []; this._text = String(t); }
  append(...kids) { kids.forEach((k) => this.appendChild(k)); return this; }
  appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
  remove() {
    if (!this.parentNode) return;
    this.parentNode.children.splice(this.parentNode.children.indexOf(this), 1);
    this.parentNode = null;
  }
  focus() { this.focused = true; }
  matches(sel) {
    const c = compound(sel);
    if (c.tag && c.tag !== this.tagName) return false;
    return c.attrs.every(([k, v]) => (v === undefined ? this.hasAttribute(k) : this.getAttribute(k) === v));
  }
  closest(sel) {
    for (let x = this; x; x = x.parentNode) if (x.matches && x.matches(sel)) return x;
    return null;
  }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  querySelectorAll(sel) {
    const found = new Set();
    sel.split(',').map((s) => s.trim().split(/\s+/)).forEach((chain) => {
      this.all().forEach((el) => {
        if (!el.matches(chain[chain.length - 1])) return;
        let at = el.parentNode;
        for (let i = chain.length - 2; i >= 0; i--) {
          while (at && at !== this.parentNode && !at.matches(chain[i])) at = at.parentNode;
          if (!at || at === this.parentNode) return;
          at = at.parentNode;
        }
        found.add(el);
      });
    });
    return this.all().filter((el) => found.has(el));
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  dispatchEvent(e) {
    e.target = this;
    for (let x = this; x; x = e.bubbles ? x.parentNode : null) (x.listeners[e.type] || []).forEach((f) => f(e));
    return true;
  }
}
const el = (tag, attrs, ...kids) => new El(tag, attrs).append(...kids);

function radio(value, checked = false) {
  const input = el('input', { type: 'radio', name: 'pay', value });
  input.checked = checked;
  return el('label', {}, input, el('span'));
}

/* A theme's checkout form holding core's part, as osc_billing_guest_checkout_fields() prints it. */
function page({ captcha = true } = {}) {
  const words = {
    'data-guest-checkout': '', 'data-url': 'https://shop.test/index.php?page=billing&action=guest_checkout',
    'data-email-bad': 'Enter a valid e-mail address.', 'data-captcha': 'Complete the security check.',
    'data-failed': 'We could not place your order.', 'data-offline': 'You are offline.', 'data-slow': 'Too many tries.',
    'data-bank-off': 'Not available: unpaid bank transfer.',
  };
  const email = el('input', { type: 'email', name: 'email', 'data-guest-email': '' });
  const err = el('span', { 'data-guest-email-err': '', hidden: '' });
  const help = el('span', { 'data-guest-email-help': '' });
  const notice = el('div', { 'data-guest-account': '', hidden: '' }, el('b', { 'data-guest-account-text': '' }));
  const answer = el('input', { type: 'hidden', name: 'cf-turnstile-response' });
  const box = el('div', { 'data-guest-captcha': '' }, el('div', { class: 'cf-turnstile' }, answer));
  const gateways = el('div', { 'data-gateways': '' }, radio('card'), radio('offline', true), radio('cod'));
  const form = el('form', { 'data-checkout': '' },
    el('input', { type: 'hidden', name: 'CSRFName', value: 'csrf-name' }),
    el('input', { type: 'hidden', name: 'CSRFToken', value: 'csrf-token' }),
    el('input', { name: 'line1', value: '1 Main St' }),
    el('div', words, email, help, err, notice, ...(captcha ? [box] : [])),
    gateways);
  return { form, email, help, err, notice, answer, box, gateways, bank: () => gateways.querySelector('input[value="offline"]') };
}

/* The script in a fresh window, with fetch answering from `replies` in turn. */
function load(replies = []) {
  const calls = [];
  const resets = [];
  const store = new Map();
  class FormData_ {
    constructor() { this.entries = []; }
    append(k, v) { this.entries.push([k, String(v)]); }
  }
  class Event_ {
    constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; }
  }
  const win = {
    document: { createElement: (t) => new El(t) },
    location: { href: 'https://shop.test/index.php?page=custom&route=aisle-checkout' },
    navigator: { onLine: true },
    sessionStorage: { getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => store.set(k, String(v)), removeItem: (k) => store.delete(k) },
    crypto: { randomUUID: () => 'uuid-' + String(calls.length).padStart(4, '0') + '-0000-0000-000000000000' },
    turnstile: { reset: () => resets.push('turnstile') },
    FormData: FormData_, Event: Event_, URL, Uint8Array, JSON, Math, Promise, Array, Object, String,
    fetch: (url, opts) => {
      calls.push({ url, opts, body: Object.fromEntries(opts.body.entries) });
      const r = replies.shift();
      if (r === 'offline') return Promise.reject(new TypeError('network'));
      return Promise.resolve({ status: r.status, json: () => (r.json === undefined ? Promise.reject(new Error('no json')) : Promise.resolve(r.json)) });
    },
  };
  win.window = win;
  vm.runInNewContext(code, win);
  // Answers built in the vm are copied out, so deepEqual compares values and not realms.
  const plain = (v) => JSON.parse(JSON.stringify(v));
  const api = win.oscGuestCheckout;
  const g = { quote: (...a) => plain(api.quote(...a)), place: (...a) => api.place(...a).then(plain) };
  return { g, calls, resets, store, win };
}

const payload = () => ({
  lines: [{ variant: 4, qty: 2 }],
  address: { id: 9, save: true, name: 'Gail', line1: '1 Main St', city: 'Austin', country: 'US' },
  shipping_method: 'standard', gateway: 'card', coupon: 'SAVE5',
});
const placed = (more = {}) => ({ status: 201, json: { order: { id: 5, number: 'A-5' }, order_url: 'https://shop.test/index.php?page=billing&action=guest_order&id=5&key=k1', next: { kind: 'html', payload: '' }, ...more } });

test('the post carries the e-mail, the order without saved-address keys, the request id and only the CSRF and captcha fields', async () => {
  const p = page();
  const { g, calls } = load([placed()]);
  p.email.value = ' Gail@Example.com ';
  p.answer.value = 'token-1';
  const res = await g.place(p.form, payload());
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'https://shop.test/index.php?page=billing&action=guest_checkout');
  assert.equal(calls[0].opts.method, 'POST');
  const body = calls[0].body;
  assert.deepEqual(Object.keys(body).sort(), ['CSRFName', 'CSRFToken', 'cf-turnstile-response', 'email', 'order', 'request_id']);
  assert.equal(body.email, 'Gail@Example.com');
  const order = JSON.parse(body.order);
  assert.deepEqual(order.address, { name: 'Gail', line1: '1 Main St', city: 'Austin', country: 'US' });
  assert.deepEqual([order.gateway, order.coupon, order.shipping_method, order.lines], ['card', 'SAVE5', 'standard', [{ variant: 4, qty: 2 }]]);
  assert.deepEqual([body.CSRFName, body.CSRFToken, body['cf-turnstile-response']], ['csrf-name', 'csrf-token', 'token-1']);
  assert.ok(body.request_id.length >= 16 && body.request_id.length <= 64);
  assert.equal(res.go, 'https://shop.test/index.php?page=billing&action=guest_order&id=5&key=k1&placed=1&pay=1', 'a gateway with its own form opens it on the order page');
});

test('a bad e-mail stops the post and shows on the field', async () => {
  const p = page();
  const { g, calls, win } = load();
  p.email.value = 'gail@example';
  p.answer.value = 'token';
  const res = await g.place(p.form, payload());
  assert.equal(calls.length, 0);
  assert.deepEqual(res.errors, [{ pointer: '/email', code: 'invalid', message: 'Enter a valid e-mail address.', shown: true }]);
  assert.equal(p.err.hidden, false);
  assert.equal(p.err.textContent, 'Enter a valid e-mail address.');
  assert.equal(p.email.getAttribute('aria-invalid'), 'true');
  assert.ok(p.email.focused);
  p.email.value = 'gail@example.com';
  p.email.dispatchEvent(new win.Event('input', { bubbles: true }));
  assert.equal(p.err.hidden, true);
  assert.equal(p.email.getAttribute('aria-invalid'), null);
});

test('a missing captcha answer stops the post; a site with no captcha needs none', async () => {
  const p = page();
  const { g, calls } = load([placed()]);
  p.email.value = 'gail@example.com';
  const res = await g.place(p.form, payload());
  assert.equal(calls.length, 0);
  assert.deepEqual(res.errors, [{ pointer: '/captcha', code: 'required', message: 'Complete the security check.' }]);

  const bare = page({ captcha: false });
  bare.email.value = 'gail@example.com';
  const ok = await g.place(bare.form, payload());
  assert.equal(calls.length, 1);
  assert.ok(ok.go);
});

test('a refused post resets the captcha and hands back the errors; a placed one does not reset it', async () => {
  const p = page();
  const { g, resets } = load([
    { status: 422, json: { errors: [{ pointer: '/captcha', code: 'required', message: 'Try the check again.' }, { pointer: '/email', code: 'invalid', message: 'That e-mail is not valid.' }] } },
    { status: 429, json: { detail: 'Too many orders in an hour.' } },
    { status: 403, json: { errors: [{ pointer: '', code: 'csrf', message: 'The page expired.' }] } },
    'offline',
    placed(),
  ]);
  p.email.value = 'gail@example.com';
  p.answer.value = 'token';
  const first = await g.place(p.form, payload());
  assert.deepEqual(resets, ['turnstile']);
  assert.deepEqual(first.errors, [
    { pointer: '/captcha', code: 'required', message: 'Try the check again.' },
    { pointer: '/email', code: 'invalid', message: 'That e-mail is not valid.', shown: true },
  ]);
  assert.equal(p.err.textContent, 'That e-mail is not valid.');
  assert.equal((await g.place(p.form, payload())).errors[0].message, 'Too many orders in an hour.');
  assert.equal((await g.place(p.form, payload())).errors[0].message, 'The page expired.');
  assert.equal((await g.place(p.form, payload())).errors[0].message, 'We could not place your order.');
  assert.equal(resets.length, 4);
  await g.place(p.form, payload());
  assert.equal(resets.length, 4);
});

test('the same order retried keeps its request id; a placed order starts a new one', async () => {
  const p = page();
  const { g, calls } = load([{ status: 422, json: { errors: [{ pointer: '/lines/0', code: 'stock', message: 'Sold out' }] } }, placed(), placed()]);
  p.email.value = 'gail@example.com';
  p.answer.value = 'token';
  await g.place(p.form, payload());
  await g.place(p.form, payload());
  await g.place(p.form, payload());
  assert.equal(calls[0].body.request_id, calls[1].body.request_id);
  assert.notEqual(calls[1].body.request_id, calls[2].body.request_id);
});

test('too_many_open turns bank transfer off while that e-mail stays typed', async () => {
  const p = page();
  const { g, calls, win } = load([{ status: 422, json: { errors: [{ pointer: '/gateway', code: 'too_many_open', message: 'This e-mail has an unpaid bank transfer order.' }] } }]);
  let changed = '';
  p.form.addEventListener('change', (e) => { changed = e.target.value; });
  p.email.value = 'Gail@example.com';
  p.answer.value = 'token';
  const res = await g.place(p.form, { ...payload(), gateway: 'offline' });
  assert.deepEqual(res.errors, [{ pointer: '/gateway', code: 'too_many_open', message: 'This e-mail has an unpaid bank transfer order.' }]);
  const bank = p.bank();
  assert.equal(bank.disabled, true);
  assert.equal(bank.checked, false);
  assert.equal(bank.closest('label').getAttribute('aria-disabled'), 'true');
  assert.equal(bank.closest('label').querySelector('[data-guest-bank-off]').textContent, 'Not available: unpaid bank transfer.');
  assert.equal(changed, 'card', 'the first other method is picked and the theme told');

  const again = await g.place(p.form, { ...payload(), gateway: 'offline' });
  assert.equal(calls.length, 1, 'bank transfer for that e-mail is not sent again');
  assert.equal(again.errors[0].code, 'too_many_open');

  // The theme paints the gateways again for a new quote; quote() puts the lock back.
  p.gateways.children.splice(0).forEach((c) => { c.parentNode = null; });
  p.gateways.append(radio('card'), radio('offline'), radio('cod'));
  assert.equal(p.bank().disabled, false);
  g.quote(p.form, { needs_account: null });
  assert.equal(p.bank().disabled, true);

  p.email.value = 'other@example.com';
  p.email.dispatchEvent(new win.Event('input', { bubbles: true }));
  assert.equal(p.bank().disabled, false);
  assert.equal(p.bank().closest('label').getAttribute('aria-disabled'), null);
  assert.equal(p.bank().closest('label').querySelector('[data-guest-bank-off]'), null);

  p.email.value = 'gail@EXAMPLE.com ';
  p.email.dispatchEvent(new win.Event('input', { bubbles: true }));
  assert.equal(p.bank().disabled, true, 'the same e-mail typed again turns it off again');
});

test('an order page on another site is refused; a gateway redirect is followed', async () => {
  const p = page();
  const { g } = load([
    placed({ order_url: 'https://evil.test/order?id=5' }),
    placed({ order_url: '//evil.test/x' }),
    placed({ next: { kind: 'redirect', payload: 'https://pay.example/checkout/abc' } }),
    placed({ next: { kind: 'redirect', payload: 'javascript:alert(1)' } }),
    placed({ order_url: '/index.php?page=billing&action=guest_order&id=5&key=k1', next: { kind: 'none', payload: '' } }),
  ]);
  p.email.value = 'gail@example.com';
  p.answer.value = 'token';
  assert.deepEqual((await g.place(p.form, payload())).errors, [{ pointer: '', code: 'failed', message: 'We could not place your order.' }], 'https://evil.test/order');
  assert.equal((await g.place(p.form, payload())).go, undefined, '//evil.test/x');
  assert.equal((await g.place(p.form, payload())).go, 'https://pay.example/checkout/abc', 'an https gateway redirect');
  assert.equal((await g.place(p.form, payload())).go, undefined, 'a javascript: gateway redirect');
  assert.equal((await g.place(p.form, payload())).go, 'https://shop.test/index.php?page=billing&action=guest_order&id=5&key=k1&placed=1', 'a relative order page here, no pay=1 without a form');
});

test('needs_account blocks Place order, shows the notice with its words and hides the captcha', () => {
  const p = page();
  const { g } = load();
  assert.deepEqual(g.quote(p.form, { needs_account: { message: 'Sign in to buy courses.' } }), { blocked: true });
  assert.equal(p.notice.hidden, false);
  assert.equal(p.notice.querySelector('[data-guest-account-text]').textContent, 'Sign in to buy courses.');
  assert.equal(p.box.hidden, true);
  assert.equal(p.help.hidden, true, 'no "No account needed" help beside the sign-in notice');
  assert.deepEqual(g.quote(p.form, { needs_account: null }), { blocked: false });
  assert.equal(p.notice.hidden, true);
  assert.equal(p.box.hidden, false);
  assert.equal(p.help.hidden, false);
  assert.deepEqual(g.quote(el('form'), { needs_account: { message: 'x' } }), { blocked: false }, 'a form without the part is left alone');
});

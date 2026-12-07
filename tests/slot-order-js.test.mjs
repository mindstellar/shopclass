// Runs the builder's saveSlotOrder() from oc-admin/themes/modern/fields/index.php against a stub DOM.
// Use: node tests/slot-order-js.test.mjs
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const page = readFileSync(new URL('../oc-admin/themes/modern/fields/index.php', import.meta.url), 'utf8');
const fn = (name) => {
  const start = page.indexOf('function ' + name + '(');
  assert.ok(start > 0, name + ' is in the page');
  let depth = 0;
  for (let i = page.indexOf('{', start); i < page.length; i++) {
    depth += page[i] === '{' ? 1 : page[i] === '}' ? -1 : 0;
    if (depth === 0) { return page.slice(start, i + 1); }
  }
  throw new Error(name + ' has no end');
};

const chip = (name) => ({ getAttribute: (k) => (k === 'data-builtin' ? name : null) });
const groups = [['description', 'title', 'photos', 'price'], ['location'], ['contact_phone', 'contact_email', 'contact_name']];
const status = { textContent: '' };
const card = {
  querySelector: (s) => (s === '.form-card-status' ? status : null),
  querySelectorAll: (s) => (s === '.lb-list > .field-chip' ? groups.flat().map(chip) : []),
};
const list = { closest: (s) => (s === '.form-card' ? card : null), getAttribute: (k) => (k === 'data-slot' ? 'listing' : null) };

const posts = [];
const states = [];
const ctx = {
  BASE: '/oc-admin/index.php', CSRF: 'csrf=1', CF_TXT: { ajaxError: 'failed' }, URLSearchParams, JSON, Array,
  setCardStatus: (el, s) => states.push(s),
  setJsMessage: () => {},
  refreshEmptyStates: () => {},
  clearTimeout: () => {},
  setTimeout: (f) => f(),
  fetch: (url, opts) => {
    posts.push({ url, body: Object.fromEntries(opts.body) });
    return { then: () => ({ then: () => ({ catch: () => {} }) }) };
  },
};
vm.runInNewContext('var saveTimers = {};' + fn('postDebounced') + fn('saveSlotOrder') + ';saveSlotOrder(list);', { ...ctx, list });

assert.equal(posts.length, 1, 'one request');
assert.match(posts[0].url, /action=form_slot_order&csrf=1$/);
assert.equal(posts[0].body.slot, 'listing');
assert.deepEqual(JSON.parse(posts[0].body.order), groups.flat(), 'every chip of every group, in the new order');
assert.deepEqual(states, ['saving'], 'the card shows Saving');
console.log('slot-order-js: ok');

// osc.postJson in ui-osc.js: sends a form POST, resolves the JSON reply, and null on a bad reply or a failure.
// Use: node tests/js/ui-osc-postjson.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { loadAdminJs } from '../lib/admin-js-context.mjs';

const root = new URL('../..', import.meta.url).pathname;
// Runs: the whole of ui-osc.js, in a vm with an empty page and a fake fetch.
const src = readFileSync(root + 'oc-admin/themes/modern/js/ui-osc.js', 'utf8');
let sent;
const run = (reply) => {
  sent = null;
  const fetch = (url, opts) => { sent = { url, opts }; return reply instanceof Error ? Promise.reject(reply) : Promise.resolve({ text: () => Promise.resolve(reply === 'bad' ? '<html>' : JSON.stringify(reply)) }); };
  return loadAdminJs(src, { fetch }).osc;
};

let osc = run({ ok: 1 });
assert.deepEqual(JSON.parse(JSON.stringify(await osc.postJson('/u', { a: '1' }))), { ok: 1 });
assert.equal(sent.url, '/u');
assert.equal(sent.opts.method, 'POST');
assert.equal(sent.opts.body.get('a'), '1');
const fd = new FormData(); fd.append('b', '2');
await run({}).postJson('/u', fd);
assert.equal(sent.opts.body.get('b'), '2');
assert.equal(await run('bad').postJson('/u', {}), null);
assert.equal(await run(new Error('net')).postJson('/u', {}), null);
console.log('ui-osc-postjson: ok');

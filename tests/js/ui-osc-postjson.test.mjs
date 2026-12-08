// osc.postJson in ui-osc.js: sends a form POST, resolves the JSON reply, and null on a bad reply or a failure.
// Use: node tests/js/ui-osc-postjson.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const root = new URL('../..', import.meta.url).pathname;
const full = readFileSync(root + 'oc-admin/themes/modern/js/ui-osc.js', 'utf8');
const at = full.indexOf('window.osc = window.osc || {};\nosc.postJson');
assert.ok(at > 0, 'osc.postJson is defined in ui-osc.js');
const src = full.slice(at);
let sent;
const run = (reply) => {
  sent = null;
  const fetchFn = (url, opts) => { sent = { url, opts }; return reply instanceof Error ? Promise.reject(reply) : Promise.resolve({ text: () => Promise.resolve(reply === 'bad' ? '<html>' : JSON.stringify(reply)) }); };
  const w = { osc: {} };
  new Function('window', 'fetch', 'osc', src + '\nreturn window.osc;')(w, fetchFn, w.osc);
  return w.osc;
};

let osc = run({ ok: 1 });
assert.deepEqual(await osc.postJson('/u', { a: '1' }), { ok: 1 });
assert.equal(sent.url, '/u');
assert.equal(sent.opts.method, 'POST');
assert.equal(sent.opts.body.get('a'), '1');
const fd = new FormData(); fd.append('b', '2');
await run({}).postJson('/u', fd);
assert.equal(sent.opts.body.get('b'), '2');
assert.equal(await run('bad').postJson('/u', {}), null);
assert.equal(await run(new Error('net')).postJson('/u', {}), null);
console.log('ui-osc-postjson: ok');

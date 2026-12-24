// Use a stub clipboard so no system clipboard or real admin data is involved.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {runInNewContext} from 'node:vm';

const script = execFileSync('php', ['-r', 'define("OC_ADMIN", true); require "tests/lib/boot.php"; require "oc-admin/themes/modern/parts/copy-text.php";'], {cwd: new URL('../../', import.meta.url), encoding: 'utf8'});
const messages = [];
const osc = {
    toast: text => messages.push(['status', text]),
    notify: (role, text) => messages.push([role, text]),
};
const navigator = {};
const copy = runInNewContext(script + '\ncopyText', {osc, navigator});
const fallback = ['error', 'Could not copy. Select the text and copy it manually.'];
await copy('example');
assert.deepEqual(messages.pop(), fallback);
navigator.clipboard = {writeText: () => Promise.reject(new Error('Denied'))};
await copy('example');
assert.deepEqual(messages.pop(), fallback);
let finish;
navigator.clipboard.writeText = text => new Promise(resolve => {
    assert.equal(text, 'example');
    finish = resolve;
});
const writing = copy('example');
assert.deepEqual(messages, []);
finish();
await writing;
assert.deepEqual(messages, [['status', 'Copied']]);

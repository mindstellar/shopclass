// oscValidateForm in ui-osc.js: a valid submit turns the submit buttons off, one that a later listener stops leaves them on.
// Use: node tests/js/ui-osc-validate-form.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { loadAdminJs } from '../lib/admin-js-context.mjs';

// Runs: the whole of ui-osc.js, in a vm with an empty page.
const src = readFileSync(new URL('../../oc-admin/themes/modern/js/ui-osc.js', import.meta.url), 'utf8');
const submit = async (stoppedLater) => {
  const button = { disabled: false };
  let listener;
  const form = {
    addEventListener: (type, fn) => { listener = fn; },
    querySelector: () => null,
    querySelectorAll: () => [button],
  };
  const ctx = loadAdminJs(src, { setTimeout });
  ctx.oscValidateForm(form, { rules: {}, messages: {} });
  const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
  listener(event);
  if (stoppedLater) { event.preventDefault(); }
  await new Promise((done) => { setTimeout(done, 10); });
  return button.disabled;
};

assert.equal(await submit(false), true);
assert.equal(await submit(true), false);
console.log('ui-osc-validate-form: ok');

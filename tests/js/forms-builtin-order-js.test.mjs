// Moving a built-in field with the keyboard posts the whole order, across groups, to form_builtin_order.
// Runs the real forms-list.js in headless Chrome. Use: node tests/js/forms-builtin-order-js.test.mjs
import assert from 'node:assert/strict';
import { withPage } from '../lib/forms-list-page.mjs';

await withPage(async ({ tab, posts }) => {
  await tab.focus('.fb-row[data-fb-field="title"] .fb-grip');
  await tab.keyboard.press('ArrowDown');
  const sent = await posts(1);
  assert.equal(sent.length, 1, 'one request');
  assert.equal(sent[0].action, 'form_builtin_order');
  assert.equal(sent[0].body.builtin, 'listing');
  assert.deepEqual(JSON.parse(sent[0].body.order), ['description', 'title', 'price', 'email', 'phone'], 'every field of every group, in the new order');
  assert.ok((await tab.evaluate(() => window.said)).includes('Moved to position 2 of 3.'), 'the move is announced');
});
console.log('forms-builtin-order-js: ok');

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
  assert.deepEqual(JSON.parse(sent[0].body.order), ['description', 'title', 'own_fields', 'price', 'email', 'phone'], 'every field of every group, in the new order');
  assert.ok((await tab.evaluate(() => window.said)).includes('Moved to position 2 of 4.'), 'the move is announced');
  // Own fields go through every group; the end of one and the start of the next are one place.
  const press = async (selector, key, n) => {
    await tab.focus(selector);
    await tab.keyboard.press(key);
    const all = await posts(n);
    assert.equal(all.length, n, `${key} on ${selector} sends one request`);
    return JSON.parse(all[n - 1].body.order).join();
  };
  const own = '[data-fb-field="own_fields"] .fb-grip';
  assert.equal(await press(own, 'ArrowDown', 2), 'description,title,price,own_fields,email,phone');
  assert.equal(await press(own, 'ArrowDown', 3), 'description,title,price,email,own_fields,phone', 'into the next group');
  assert.equal(await press(own, 'ArrowUp', 4), 'description,title,price,own_fields,email,phone', 'and back to the end of the first');
  assert.equal(await press(own, 'Home', 5), 'own_fields,description,title,price,email,phone');
  assert.equal(await press('.fb-part:last-child .fb-part-grip', 'ArrowUp', 6), 'email,phone,own_fields,description,title,price', 'a heading moves its group');
  assert.ok((await tab.evaluate(() => window.said)).includes('Moved to position 1 of 2.'), 'the group move is announced');
});
console.log('forms-builtin-order-js: ok');

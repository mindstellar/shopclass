// The Forms list behaviour (forms-list.js) in headless Chrome: reorder, Add field popover, search, collapse,
// current form, New form and the delete dialogs. Use: node tests/forms-list-js.test.mjs
import assert from 'node:assert/strict';
import { withPage } from './lib/forms-list-page.mjs';

const ids = (tab, sel) => tab.$$eval(sel + ' > .fb-row', (rows) => rows.map((r) => r.getAttribute('data-field-id')));
let ran = false;

ran = await withPage(async ({ tab, posts }) => {
  await tab.focus('#fb-rows-3 .fb-row[data-field-id="11"] .fb-grip');
  await tab.keyboard.press('End');
  const sent = await posts(1);
  assert.equal(sent[0].action, 'form_set_fields');
  assert.deepEqual(sent[0].body, { form_id: '3', fields: '["12","11"]' }, 'the form posts its whole new order');
  assert.ok((await tab.evaluate(() => window.said)).some((m) => /2\D+2/.test(m)), 'the new position and the row count are announced');
}) || ran;

// Add field popover: it is a dialog named for the form; the reuse list leaves out fields the form has and narrows to the typed text.
const reuseNames = (tab, form) => tab.$$eval(`[data-fb-form="${form}"] .fb-reuse li:not([hidden]) b`, (els) => els.map((e) => e.textContent));
ran = await withPage(async ({ tab, posts }) => {
  await tab.click('[data-fb-form="3"] [data-fb-add]');
  assert.equal(await tab.$eval('[data-fb-form="3"] .fb-pop', (e) => e.getAttribute('aria-label')), 'Add a field to Vehicle details');
  assert.equal(await tab.$eval('[data-fb-form="3"] [data-fb-add]', (e) => e.getAttribute('aria-expanded')), 'true');
  assert.equal(await tab.evaluate(() => document.activeElement.type), 'search', 'focus starts in the search box');
  assert.deepEqual(await reuseNames(tab, 3), ['Bedrooms', 'Warranty']);
  await tab.type('[data-fb-form="3"] .fb-pop input', 'war');
  assert.deepEqual(await reuseNames(tab, 3), ['Warranty']);
  assert.equal(await tab.$eval('[data-fb-form="3"] .fb-pop-title', (e) => e.textContent), 'Create “war” as');
  await tab.waitForFunction(() => window.said.some((m) => /\b1\b/.test(m)));
  await tab.click('[data-fb-form="3"] .fb-reuse-item[data-fb-reuse="14"]');
  assert.deepEqual((await posts(1))[0].body, { form_id: '3', fields: '["11","12","14"]' });
  assert.equal(await tab.$eval('section[data-fb-form="3"] .osc-count', (e) => e.textContent), '3', 'the count follows');
  assert.equal(await tab.$eval('[data-fb-form="3"] .fb-pop', (e) => e.hidden), true, 'the popover closes');
  assert.equal(await tab.evaluate(() => document.activeElement.hasAttribute('data-fb-add')), true, 'focus returns to Add field');
  await tab.click('[data-fb-form="3"] [data-fb-add]');
  assert.deepEqual(await reuseNames(tab, 3), ['Bedrooms'], 'a field just added is no longer offered');
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-reuse-item[data-fb-reuse="14"] small', (e) => e.textContent), 'In Vehicle details', 'the other forms see where it is now');
}) || ran;

// Create: a name and a type post add_field, then the form's new list; the new row opens in the editor.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => { window.replies.add_field = { error: 0, field_id: 20, field_name: 'Engine size', field_type: 'NUMBER', type_label: 'Number' }; });
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  await tab.type('[data-fb-form="4"] .fb-pop input', 'Engine size');
  await tab.click('[data-fb-form="4"] .fb-type-btn[data-fb-type="NUMBER"]');
  const sent = await posts(2);
  assert.equal(sent[0].action, 'add_field');
  assert.deepEqual(sent[0].body, { s_name: 'Engine size', field_type: 'NUMBER' });
  assert.equal(sent[1].action, 'form_set_fields');
  assert.deepEqual(sent[1].body, { form_id: '4', fields: '["13","20"]' });
  assert.equal(await tab.$eval('#fb-rows-4 .fb-row:last-child .fb-name b', (e) => e.textContent), 'Engine size');
  assert.equal((await tab.evaluate(() => window.edited)).pop(), 'row-20', 'the new row is opened');
  await tab.click('[data-fb-form="3"] [data-fb-add]');
  assert.ok((await reuseNames(tab, 3)).includes('Engine size'), 'the new field can be reused');
}) || ran;

// A type with no name typed posts nothing and says why.
ran = await withPage(async ({ tab }) => {
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  await tab.click('[data-fb-form="4"] .fb-type-btn[data-fb-type="TEXT"]');
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-pop-error', (e) => e.hidden ? '' : e.textContent), 'Type a name first.');
  assert.equal(await tab.evaluate(() => document.activeElement.type), 'search');
  assert.equal(await tab.evaluate(() => window.posts.length), 0);
}) || ran;

// A refused name keeps the popover open with the server's message and the matching field on offer.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => { window.replies.add_field = { error: 1, msg: 'Sorry, you already have a field with that name' }; });
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  await tab.type('[data-fb-form="4"] .fb-pop input', 'Model');
  await tab.click('[data-fb-form="4"] .fb-type-btn[data-fb-type="TEXT"]');
  await posts(1);
  await tab.waitForFunction(() => !document.querySelector('[data-fb-form="4"] .fb-pop-error').hidden);
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-pop-error', (e) => e.textContent), 'Sorry, you already have a field with that name');
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-pop', (e) => e.hidden), false);
  assert.deepEqual(await reuseNames(tab, 4), ['Model']);
  assert.equal(await tab.evaluate(() => window.posts.length), 1, 'no second post');
}) || ran;

// Keyboard: type a name, Down into the grid, arrows, Enter creates; Escape closes and returns focus; Tab stays inside.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => { window.replies.add_field = { error: 0, field_id: 21, field_name: 'Roof', field_type: 'NUMBER', type_label: 'Number' }; });
  await tab.focus('[data-fb-form="4"] [data-fb-add]');
  await tab.keyboard.press('Enter');
  await tab.keyboard.type('Roof');
  await tab.keyboard.press('ArrowDown');
  assert.equal(await tab.evaluate(() => document.activeElement.getAttribute('data-fb-type')), 'TEXT');
  await tab.keyboard.press('ArrowRight');
  assert.equal(await tab.evaluate(() => document.activeElement.getAttribute('data-fb-type')), 'NUMBER');
  await tab.keyboard.press('Enter');
  assert.deepEqual((await posts(1))[0].body, { s_name: 'Roof', field_type: 'NUMBER' });
}) || ran;
ran = await withPage(async ({ tab }) => {
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  await tab.keyboard.down('Shift');
  await tab.keyboard.press('Tab');
  await tab.keyboard.up('Shift');
  assert.equal(await tab.evaluate(() => document.activeElement.closest('.fb-pop') !== null), true, 'Shift+Tab from the search box wraps inside');
  await tab.keyboard.press('Escape');
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-pop', (e) => e.hidden), true);
  assert.equal(await tab.evaluate(() => document.activeElement.hasAttribute('data-fb-add')), true);
  await tab.click('[data-fb-form="4"] [data-fb-add]');
  await tab.click('#fb-search');
  assert.equal(await tab.$eval('[data-fb-form="4"] .fb-pop', (e) => e.hidden), true, 'a click outside closes it');
}) || ran;

// Search hides rows, forms and nav items that do not match, and says so when nothing does.
ran = await withPage(async ({ tab }) => {
  await tab.type('#fb-search', 'mod');
  assert.deepEqual(await tab.$$eval('.fb-row:not([hidden])', (r) => r.map((e) => e.querySelector('b').textContent)), ['Model']);
  assert.equal(await tab.$eval('[data-fb-form="4"]', (e) => e.hidden), true);
  assert.equal(await tab.$$eval('.fb-nav li[hidden]', (e) => e.length), 2);
  await tab.type('#fb-search', 'zzz');
  assert.equal(await tab.$eval('[data-fb-nomatch]', (e) => e.textContent), 'Nothing matches.');
  await tab.$eval('#fb-search', (e) => { e.value = ''; e.dispatchEvent(new Event('input')); });
  assert.equal(await tab.$$eval('.fb-row[hidden], .fb-card[hidden], [data-fb-nomatch]', (e) => e.length), 0, 'clearing shows everything again');
}) || ran;

// First visit: only the first custom form is open. A stored set wins after that. The toggle stores the state.
ran = await withPage(async ({ tab }) => {
  assert.deepEqual(await tab.$$eval('.fb-card.is-collapsed', (c) => c.map((e) => e.getAttribute('data-fb-form'))), ['4']);
  await tab.click('[data-fb-form="3"] .fb-toggle');
  assert.equal(await tab.evaluate(() => localStorage.getItem('cf_collapsed_forms')), '["3","4"]');
  assert.equal(await tab.$eval('[data-fb-form="3"] .fb-toggle', (e) => e.getAttribute('aria-expanded')), 'false');
}) || ran;
ran = await withPage(async ({ tab }) => {
  assert.deepEqual(await tab.$$eval('.fb-card.is-collapsed', (c) => c.map((e) => e.getAttribute('data-fb-form'))), ['3']);
}, { storage: '["3"]' }) || ran;

// The navigator picks the current form; clicking inside a card does too.
ran = await withPage(async ({ tab }) => {
  await tab.click('.fb-nav-item[href="#fb-form-4"]');
  assert.deepEqual(await tab.$$eval('.fb-card.is-current', (c) => c.map((e) => e.getAttribute('data-fb-form'))), ['4']);
  assert.equal(await tab.$eval('.fb-nav-item[href="#fb-form-4"]', (e) => e.getAttribute('aria-current')), 'true');
  assert.equal(await tab.$$eval('.fb-nav-item[aria-current]', (e) => e.length), 1);
  await tab.click('[data-fb-form="3"] .fb-open');
  assert.equal(await tab.$eval('.fb-card.is-current', (e) => e.getAttribute('data-fb-form')), '3');
}) || ran;

// New form: one add_group post carries the name and the ticked categories; the card, nav item and summary
// appear, the new form is current and focus goes to its Add field button.
const openNewForm = (tab, replies = {}) => tab.evaluate((r) => { Object.assign(window.replies, r); document.body.insertAdjacentHTML('beforeend', '<button data-fb-new="form" id="nf">New</button>'); }, replies).then(() => tab.click('#nf'));
const tickBox = (tab, id) => tab.click(`#addDialogForm input[value="${id}"]`);
ran = await withPage(async ({ tab, posts }) => {
  await openNewForm(tab, { add_group: { error: 0, group_id: 9, group_name: 'Boats <b>' } });
  await tab.type('#addDialogName', 'Boats <b>');
  await tickBox(tab, 8);
  await tickBox(tab, 6);
  await tab.click('#addDialogForm [type="submit"]');
  const sent = await posts(1);
  assert.equal(sent[0].action, 'add_group');
  assert.deepEqual(await tab.evaluate(() => window.pairs[0]), [['group_name', 'Boats <b>'], ['categories[]', '8'], ['categories[]', '6']], 'one post: the name and each ticked category');
  await tab.waitForSelector('[data-fb-form="9"]');
  assert.equal(await tab.$eval('[data-fb-form="9"] .fb-card-title', (e) => e.firstChild.textContent), 'Boats <b>', 'the name is text, not markup');
  assert.equal(await tab.$eval('[data-fb-form="9"] .fb-cats-names', (e) => e.textContent), 'Shown on: Boats, Property');
  assert.equal(await tab.$eval('[data-fb-form="9"] .fb-cats', (e) => e.classList.contains('is-none')), false);
  assert.equal(await tab.$$eval('.fb-nav-item[href="#fb-form-9"]', (e) => e.length), 1);
  assert.equal(await tab.$$eval('.fb-nav-item[href="#fb-form-9"] .fb-warn', (e) => e.length), 0, 'a form with categories has no warning');
  assert.equal(await tab.$eval('.fb-card.is-current', (e) => e.getAttribute('data-fb-form')), '9');
  assert.deepEqual(await tab.$$eval('[data-fb-summary-slot] .fb-chips li', (e) => e.map((li) => li.textContent)), ['Boats', 'Property'], 'its summary names the categories');
  assert.equal(await tab.$('form.fb-form'), null, 'no editor opens');
  assert.equal(await tab.evaluate(() => document.activeElement.hasAttribute('data-fb-add') && document.activeElement.closest('.fb-card').dataset.fbForm), '9', 'focus is on its Add field button');
}) || ran;

// A form made with no category says so on the card and in the navigator.
ran = await withPage(async ({ tab }) => {
  await openNewForm(tab, { add_group: { error: 0, group_id: 9, group_name: 'Boats' } });
  await tab.type('#addDialogName', 'Boats');
  await tab.click('#addDialogForm [type="submit"]');
  await tab.waitForSelector('[data-fb-form="9"]');
  assert.equal(await tab.$eval('[data-fb-form="9"] .fb-cats', (e) => e.classList.contains('is-none')), true);
  assert.equal(await tab.$eval('.fb-nav-item[href="#fb-form-9"] small', (e) => e.textContent), 'Not shown anywhere yet');
  assert.equal(await tab.$$eval('.fb-nav-item[href="#fb-form-9"] .fb-warn', (e) => e.length), 1);
  assert.equal(await tab.$eval('[data-fb-summary-slot] .fb-quiet', (e) => e.textContent), 'Not shown anywhere yet');
}) || ran;

// An empty name posts nothing; a refused post keeps the dialog open with the server's words.
ran = await withPage(async ({ tab, posts }) => {
  await openNewForm(tab, { add_group: { error: 1, msg: 'Form could not be created' } });
  await tab.click('#addDialogForm [type="submit"]');
  assert.equal(await tab.$eval('#addDialogError', (e) => e.textContent), 'Give it a name.');
  assert.equal(await tab.evaluate(() => window.posts.length), 0);
  await tab.type('#addDialogName', 'Boats');
  await tab.click('#addDialogForm [type="submit"]');
  await posts(1);
  await tab.waitForFunction(() => document.getElementById('addDialogError').textContent === 'Form could not be created');
  assert.equal(await tab.$eval('#addDialog', (e) => e.open), true);
  assert.equal(await tab.$('[data-fb-form="9"]'), null);
}) || ran;

// The category tree: the count follows the ticks, a parent ticks its children and shows a dash while only some are ticked.
const treeText = (tab, sel) => tab.$eval(sel, (e) => e.textContent);
ran = await withPage(async ({ tab }) => {
  await openNewForm(tab);
  const count = () => treeText(tab, '#addDialogForm [data-fb-tree-count]');
  const parent = '#addDialogForm input[value="5"]';
  assert.equal(await count(), '0 of 4 selected');
  assert.equal(await treeText(tab, '#addDialogForm li .fb-tree-n'), '2', 'a parent shows how many are below it');
  await tickBox(tab, 8);
  assert.equal(await count(), '1 of 4 selected');
  assert.equal(await treeText(tab, '#addDialogForm li .fb-tree-n'), '2 · 1 selected');
  assert.equal(await tab.$eval(parent, (e) => e.indeterminate && !e.checked), true, 'some below: a dash, not ticked');
  await tickBox(tab, 7);
  assert.equal(await tab.$eval(parent, (e) => e.checked && !e.indeterminate), true, 'all below ticked: the parent is ticked');
  await tickBox(tab, 7);
  assert.equal(await tab.$eval(parent, (e) => !e.checked && e.indeterminate), true, 'one unticked: the parent is not');
  await tickBox(tab, 5);
  assert.deepEqual(await tab.$$eval('#addDialogForm input[name="categories[]"]:checked', (e) => e.map((b) => b.value)), ['5', '7', '8'], 'ticking a parent ticks its children');
  assert.equal(await count(), '3 of 4 selected');
  await tickBox(tab, 5);
  assert.equal(await count(), '0 of 4 selected', 'unticking it clears them');
  await tab.click('#addDialogForm .fb-tree-fold');
  assert.equal(await tab.$eval('#addDialogForm .fb-tree-fold', (e) => e.getAttribute('aria-expanded')), 'true');
  assert.equal(await tab.$eval('#addDialogForm li', (e) => e.classList.contains('is-open')), true);
}) || ran;

// Find a category narrows the tree; a match inside a branch keeps the branch; Enter does not send the form.
ran = await withPage(async ({ tab }) => {
  await openNewForm(tab);
  const shown = () => tab.$$eval('#addDialogForm .fb-tree li', (lis) => lis.filter((li) => !li.hidden).map((li) => li.querySelector('.fb-check span').textContent));
  await tab.type('#addDialogForm .fb-tree-top input', 'boa');
  assert.deepEqual(await shown(), ['Vehicles', 'Boats']);
  assert.equal(await tab.$eval('#addDialogForm .fb-tree', (e) => e.classList.contains('is-finding')), true);
  await tab.keyboard.press('Enter');
  assert.equal(await tab.evaluate(() => window.posts.length), 0, 'Enter in Find sends nothing');
  await tab.type('#addDialogForm .fb-tree-top input', 'zzz');
  assert.equal(await tab.$$eval('#addDialogForm .fb-tree-none', (e) => e.length), 1);
  await tab.$eval('#addDialogForm .fb-tree-top input', (e) => { e.value = ''; e.dispatchEvent(new Event('input', { bubbles: true })); });
  assert.deepEqual(await shown(), ['Vehicles', 'Cars', 'Boats', 'Property']);
  assert.equal(await tab.$$eval('#addDialogForm .fb-tree-none', (e) => e.length), 0);
}) || ran;

// The dialog starts blank each time it opens.
ran = await withPage(async ({ tab }) => {
  await openNewForm(tab);
  await tab.type('#addDialogName', 'Half done');
  await tickBox(tab, 5);
  await tab.evaluate(() => document.getElementById('addDialog').close());
  await tab.click('#nf');
  assert.equal(await tab.$eval('#addDialogName', (e) => e.value), '');
  assert.equal(await treeText(tab, '#addDialogForm [data-fb-tree-count]'), '0 of 4 selected');
  assert.equal(await tab.$eval('#addDialogForm li', (e) => e.classList.contains('is-open')), false);
}) || ran;

// The form editor's tree works the same: it starts with the saved ticks, its branch open, and counts them.
ran = await withPage(async ({ tab }) => {
  await tab.click('[data-fb-form="3"] [data-fb-edit="form"]');
  await tab.waitForSelector('form.fb-form .fb-tree');
  assert.equal(await treeText(tab, '.fb-pane .fb-tree [data-fb-tree-count], #fb-pane [data-fb-tree-count]'), '1 of 4 selected');
  assert.equal(await tab.$eval('#fb-pane li', (e) => e.classList.contains('is-open')), true, 'the branch with a tick starts open');
  assert.equal(await tab.$eval('#fb-pane input[value="5"]', (e) => e.indeterminate), true);
  await tab.click('#fb-pane input[value="6"]');
  assert.equal(await treeText(tab, '#fb-pane [data-fb-tree-count]'), '2 of 4 selected');
}) || ran;

// Delete field and delete form: the dialog asks, then the rows or card go and the pane closes.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<button data-fb-delete-field="12" id="df">x</button><button data-fb-delete-form="4" id="dg">x</button>'); window.replies.delete_field = { ok: 'gone' }; window.replies.delete_group = { ok: 'gone' }; });
  await tab.click('#df');
  assert.equal(await tab.$eval('#deleteModal', (e) => e.open), true);
  await tab.click('#deleteSubmit');
  assert.deepEqual((await posts(1))[0], { action: 'delete_field', body: { id: '12' } });
  await tab.waitForFunction(() => !document.querySelector('.fb-row[data-field-id="12"]'));
  assert.equal(await tab.$eval('[data-fb-form="3"] .osc-count', (e) => e.textContent), '1');
  await tab.click('#dg');
  await tab.click('#deleteGroupSubmit');
  assert.deepEqual((await posts(2))[1], { action: 'delete_group', body: { id: '4' } });
  await tab.waitForFunction(() => !document.querySelector('[data-fb-form="4"]'));
  assert.equal(await tab.$$eval('.fb-nav-item[href="#fb-form-4"]', (e) => e.length), 0);
  assert.equal(await tab.evaluate(() => window.paneClosed), 2);
}) || ran;

// A refused delete keeps the row and shows the message.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<button data-fb-delete-field="12" id="df">x</button>'); window.replies.delete_field = { error: 'nope' }; });
  await tab.click('#df');
  await tab.click('#deleteSubmit');
  await posts(1);
  await tab.waitForFunction(() => window.errors.length > 0);
  assert.equal(await tab.$$eval('.fb-row[data-field-id="12"]', (e) => e.length), 1);
  assert.deepEqual(await tab.evaluate(() => window.errors), ['error:nope']);
}) || ran;

// Remove from this form saves the form without the field and closes the pane.
ran = await withPage(async ({ tab, posts }) => {
  await tab.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<button id="rm" data-fb-remove-field="11" data-fb-form-id="3">x</button>'));
  await tab.click('#rm');
  assert.deepEqual((await posts(1))[0].body, { form_id: '3', fields: '["12"]' });
  assert.equal(await tab.evaluate(() => window.paneClosed), 1);
}) || ran;

// The summary follows the current form, and its counts follow the rows.
ran = await withPage(async ({ tab, posts }) => {
  const summary = () => tab.$eval('[data-fb-summary-slot] .fb-summary', (e) => e.textContent);
  await tab.click('.fb-nav-item[href="#fb-form-4"]');
  assert.equal(await summary(), 'Property details · 1 field · 0 required');
  await tab.click('.fb-nav-item[href="#fb-form-3"]');
  await tab.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<button id="rm" data-fb-remove-field="11" data-fb-form-id="3">x</button>'));
  await tab.click('#rm');
  await posts(1);
  assert.equal(await summary(), 'Vehicle details · 1 field · 0 required');
}) || ran;

// A search opens every card with a match without storing it; clearing it brings the stored state back.
ran = await withPage(async ({ tab }) => {
  assert.equal(await tab.$eval('[data-fb-form="4"]', (e) => e.classList.contains('is-collapsed')), true);
  await tab.type('#fb-search', 'bed');
  assert.equal(await tab.$eval('[data-fb-form="4"]', (e) => e.classList.contains('is-collapsed')), false);
  assert.equal(await tab.evaluate(() => localStorage.getItem('cf_collapsed_forms')), null);
  await tab.$eval('#fb-search', (e) => { e.value = ''; e.dispatchEvent(new Event('input')); });
  assert.equal(await tab.$eval('[data-fb-form="4"]', (e) => e.classList.contains('is-collapsed')), true);
}) || ran;

// A new form gets a summary with a Change button for it, and the Forms tab counts it; deleting one counts down.
ran = await withPage(async ({ tab }) => {
  await openNewForm(tab, { add_group: { error: 0, group_id: 9, group_name: 'Boats' } });
  await tab.type('#addDialogName', 'Boats');
  await tab.click('#addDialogForm [type="submit"]');
  await tab.waitForSelector('[data-fb-form="9"]');
  assert.equal(await tab.$eval('.osc-tabnav .osc-count', (e) => e.textContent), '4');
  assert.equal(await tab.$eval('[data-fb-summary-slot] [data-fb-edit="form"]', (e) => e.getAttribute('data-fb-form')), '9');
  await tab.evaluate(() => { window.replies.delete_group = { ok: 'gone' }; document.body.insertAdjacentHTML('beforeend', '<button data-fb-delete-form="9" id="dg">x</button>'); });
  await tab.click('#dg');
  await tab.click('#deleteGroupSubmit');
  await tab.waitForFunction(() => !document.querySelector('[data-fb-form="9"]'));
  assert.equal(await tab.$eval('.osc-tabnav .osc-count', (e) => e.textContent), '3');
}) || ran;

// An open editor belongs to the current form: the navigator, expanding a card and a click in another card
// close it. A click in its own card keeps it. A dirty editor asks once, and Keep editing changes nothing.
const openEditor = (tab, id) => tab.evaluate((i) => document.querySelector('.fb-row[data-field-id="' + i + '"] .fb-open').click(), id).then(() => tab.waitForSelector('form.fb-form'));
const currentForm = (tab) => tab.$eval('.fb-card.is-current', (e) => e.dataset.fbForm || e.dataset.fbSlot);
ran = await withPage(async ({ tab }) => {
  await openEditor(tab, 11);
  await tab.click('.fb-nav-item[href="#fb-form-4"]');
  assert.equal(await tab.$('form.fb-form'), null, 'the navigator closes the editor');
  assert.equal(await currentForm(tab), '4');
  await openEditor(tab, 13);
  await tab.click('.fb-nav-item[href="#fb-form-4"]');
  assert.notEqual(await tab.$('form.fb-form'), null, 'the same form keeps its editor');
}) || ran;
ran = await withPage(async ({ tab }) => {
  await openEditor(tab, 11);
  await tab.click('[data-fb-form="3"] .fb-card-head');
  assert.notEqual(await tab.$('form.fb-form'), null, 'a click in its own card keeps the editor');
  await tab.click('[data-fb-form="4"] .fb-card-head .fb-card-title');
  assert.equal(await tab.$('form.fb-form'), null, 'a click in another card closes it');
  assert.equal(await currentForm(tab), '4');
}) || ran;
ran = await withPage(async ({ tab }) => {
  await openEditor(tab, 11);
  await tab.click('[data-fb-form="3"] .fb-toggle');
  assert.equal(await currentForm(tab), '3', 'collapsing a card changes nothing');
  assert.notEqual(await tab.$('form.fb-form'), null);
  await tab.click('[data-fb-form="4"] .fb-toggle');
  assert.equal(await currentForm(tab), '4', 'expanding it makes it current');
  assert.equal(await tab.$('form.fb-form'), null);
}) || ran;
ran = await withPage(async ({ tab }) => {
  await openEditor(tab, 11);
  await tab.type('form.fb-form input', 'x');
  await tab.click('[data-fb-form="4"] .fb-card-head .fb-card-title');
  await tab.waitForSelector('#discardModal[open]');
  await tab.click('#discardModal [data-osc-dialog-close]');
  await tab.waitForFunction(() => !document.querySelector('#discardModal[open]'));
  assert.equal(await currentForm(tab), '3', 'Keep editing leaves the old form current');
  assert.notEqual(await tab.$('form.fb-form'), null);
  await tab.click('[data-fb-form="4"] .fb-open');
  await tab.waitForSelector('#discardModal[open]');
  await tab.click('#discardModal [data-osc-dialog-close]');
  await tab.waitForFunction(() => !document.querySelector('#discardModal[open]'));
  assert.equal(await currentForm(tab), '3', 'opening a row in another card does not switch before the poster agrees');
  assert.equal(await tab.$eval('.fb-row[data-field-id="11"]', (r) => r.classList.contains('is-selected')), true);
}) || ran;

if (ran) { console.log('forms-list-js: ok'); }

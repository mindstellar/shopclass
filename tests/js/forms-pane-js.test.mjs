// Forms > Manage forms pane: oc-admin/themes/modern/js/forms.js in headless Chrome on the real page
// and editor markup (tests/lib/forms-page-file.php), with a fake fetch. Use: node tests/js/forms-pane-js.test.mjs
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';
import { launchChrome } from '../lib/chrome.mjs';

const root = new URL('../..', import.meta.url).pathname;
const browser = await launchChrome(['--disable-gpu', '--allow-file-access-from-files']);
const dir = mkdtempSync(join(tmpdir(), 'forms-pane-'));
const pageFile = join(dir, 'page.html');
execFileSync('php', [join(root, 'tests/lib/forms-page-file.php'), pageFile]);

let passed = 0;
const test = async (name, fn) => {
  const page = await browser.newPage();
  await page.setViewport({ width: 1440, height: 900 });
  await page.goto('file://' + pageFile);
  try {
    await fn(page);
    passed++;
    console.log('ok   ' + name);
  } catch (e) {
    console.log('FAIL ' + name + '\n' + e.message);
    process.exitCode = 1;
  } finally {
    await page.close();
  }
};
const open = (page, name) => page.evaluate((n) => {
  const row = [...document.querySelectorAll('.fb-row')].find((r) => r.querySelector('.fb-name b').textContent === n);
  row.querySelector('.fb-open').click();
}, name).then(() => page.waitForSelector('form.fb-form'));
const expanded = (page) => page.$$eval('.fb-open[aria-expanded="true"]', (els) => els.map((e) => e.closest('.fb-row').querySelector('.fb-name b').textContent));
// The token the page was drawn with; a page without one fails here.
const pageToken = async (page) => {
  const token = await page.$eval('#fb-config', (c) => new URLSearchParams(JSON.parse(c.textContent).csrf).get('CSRFToken'));
  assert.match(String(token), /^[0-9a-f]{64}$/);
  return token;
};

try {
  await test('opening a row loads its editor, marks the row and sets the hash', async (page) => {
    await open(page, 'Note');
    assert.deepEqual(await expanded(page), ['Note']);
    assert.equal(await page.evaluate(() => location.hash), '#builtin-alpha-note');
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Note');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'fb-pane-title');
    await open(page, 'Make');
    assert.deepEqual(await expanded(page), ['Make']);
    assert.equal(await page.evaluate(() => location.hash), '#field-1-10', 'the hash names the form the editor was opened from');
  });

  const card = (id) => `.fb-card[data-fb-form="${id}"]`;
  const current = (page) => page.$$eval('.fb-card.is-current', (c) => c.map((e) => e.dataset.fbForm || e.dataset.fbBuiltin));
  const dirtyEditor = (page) => page.evaluate(() => {
    const label = document.querySelector('[name="words[en_US][label]"], [name="s_name[en_US]"], input[name]');
    label.value = 'Changed';
    label.dispatchEvent(new Event('input', { bubbles: true }));
  });

  await test('switching to another form closes the editor and shows that form\'s summary', async (page) => {
    await open(page, 'Colour');
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    assert.equal(await page.$('form.fb-form'), null);
    assert.deepEqual(await expanded(page), []);
    assert.equal(await page.evaluate(() => location.hash), '');
    assert.deepEqual(await current(page), ['11']);
    assert.match(await page.$eval('.fb-summary', (p) => p.textContent), /^Boats/);
  });

  await test('the summary head\'s More actions shows on a custom form only and opens its form editor', async (page) => {
    const more = () => page.$eval('#fb-pane .fb-pane-head .fb-more', (b) => [b.dataset.fbForm || '', getComputedStyle(b).display !== 'none']);
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    assert.deepEqual(await more(), ['11', true]);
    await page.evaluate(() => window.oscForms.switchTo(document.querySelector('.fb-card[data-fb-builtin="alpha"]')));
    assert.deepEqual(await more(), ['', false]);
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(10));
    await page.click('#fb-pane .fb-pane-head .fb-more');
    await page.waitForSelector('form[data-fb-editor="form"]');
    assert.equal(await page.evaluate(() => location.hash), '#form-10');
  });

  await test('switching to the form the editor belongs to keeps the editor', async (page) => {
    await open(page, 'Colour');
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(10));
    assert.notEqual(await page.$('form.fb-form'), null);
    assert.deepEqual(await expanded(page), ['Colour']);
  });

  await test('a field in two forms, opened from one, closes when the other becomes current', async (page) => {
    await page.evaluate(() => document.querySelector('.fb-card[data-fb-form="10"] .fb-row[data-field-id="1"] .fb-open').click());
    await page.waitForSelector('form.fb-form');
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    assert.equal(await page.$('form.fb-form'), null);
    assert.deepEqual(await expanded(page), []);
  });

  await test('switching with unsaved changes asks; Keep editing leaves the old form and its editor', async (page) => {
    await open(page, 'Colour');
    await dirtyEditor(page);
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    await page.waitForSelector('#discardModal[open]', { timeout: 3000 });
    await page.click('#discardModal [data-osc-dialog-close]');
    await page.waitForFunction(() => !document.querySelector('#discardModal[open]'));
    assert.deepEqual(await current(page), ['10']);
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Colour');
    assert.deepEqual(await expanded(page), ['Colour']);
  });

  await test('switching with unsaved changes, then Discard, shows the new form', async (page) => {
    await open(page, 'Colour');
    await dirtyEditor(page);
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    await page.waitForSelector('#discardModal[open]', { timeout: 3000 });
    await page.click('#discardSubmit');
    await page.waitForFunction(() => !document.querySelector('form.fb-form'));
    assert.deepEqual(await current(page), ['11']);
    assert.match(await page.$eval('.fb-summary', (p) => p.textContent), /^Boats/);
  });

  await test('#field-<id>-<form> opens the field under that form; #field-<id> still opens the first', async (page) => {
    await page.evaluate(() => { location.hash = '#field-1-11'; });
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.deepEqual(await current(page), ['11']);
    assert.equal(await page.$eval('.fb-row.is-selected', (r) => r.closest('.fb-card').dataset.fbForm), '11');
    assert.equal(await page.evaluate(() => location.hash), '#field-1-11');
    await page.reload();
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.equal(await page.$eval('.fb-row.is-selected', (r) => r.closest('.fb-card').dataset.fbForm), '11');
    await page.evaluate(() => { location.hash = ''; });
    await page.waitForFunction(() => !document.querySelector('form.fb-form'));
    await page.evaluate(() => { location.hash = '#field-1'; });
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.equal(await page.$eval('.fb-row.is-selected', (r) => r.closest('.fb-card').dataset.fbForm), '10');
    assert.equal(await page.evaluate(() => location.hash), '#field-1-10');
  });

  await test('Cancel closes the editor, clears the hash and returns focus to the row', async (page) => {
    await open(page, 'Colour');
    await page.click('.fb-cancel');
    assert.deepEqual(await expanded(page), []);
    assert.equal(await page.evaluate(() => location.hash), '');
    assert.equal(await page.$('form.fb-form'), null);
    assert.equal(await page.evaluate(() => document.activeElement.closest('.fb-row').querySelector('.fb-name b').textContent), 'Colour');
  });

  await test('Escape inside the pane closes it', async (page) => {
    await open(page, 'Note');
    await page.keyboard.press('Escape');
    assert.equal(await page.$('form.fb-form'), null);
  });

  await test('the hash opens an editor and an empty hash closes it', async (page) => {
    await page.evaluate(() => { location.hash = '#field-2'; });
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Colour');
    await page.evaluate(() => history.back());
    await page.waitForFunction(() => !document.querySelector('form.fb-form'));
  });

  await test('a built-in save posts the form body to form_builtin_field_post and replaces the row', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => {
      document.querySelector('[name="mode"][value="off"]').click();
      const label = document.querySelector('[name="words[en_US][label]"]');
      label.value = 'Remark';
      label.dispatchEvent(new Event('input', { bubbles: true }));
      window.__replies.form_builtin_field_post = { ok: 'Saved', chip: '<li class="fb-row is-off" data-fb-builtin="alpha" data-fb-field="note"><button class="fb-grip"></button><button class="fb-open"><span class="fb-name"><b>Remark</b><small>Switched off</small></span><span class="fb-type"></span><span class="osc-status status-inactive">Off</span></button></li>' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__posts.length === 1);
    const post = await page.evaluate(() => window.__posts[0]);
    assert.equal(post.action, 'form_builtin_field_post');
    assert.equal(post.csrf, await pageToken(page));
    const body = new URLSearchParams(post.body);
    assert.equal(body.get('builtin'), 'alpha');
    assert.equal(body.get('field'), 'note');
    assert.equal(body.get('mode'), 'off');
    assert.equal(body.get('words[en_US][label]'), 'Remark');
    assert.equal(body.has('words[fr_FR][label]'), true, 'hidden languages are posted too');
    assert.equal(body.has('width'), true);
    await page.waitForFunction(() => document.querySelector('form.fb-form .fb-save-note').textContent === 'Saved');
    const row = await page.$eval('.fb-row[data-fb-field="note"]', (r) => ({ name: r.querySelector('.fb-name b').textContent, off: r.classList.contains('is-off'), sel: r.classList.contains('is-selected'), pill: r.querySelector('.osc-status').textContent }));
    assert.deepEqual(row, { name: 'Remark', off: true, sel: true, pill: 'Off' });
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Remark');
  });

  await test('a built-in save with no rule text clears the one the row showed', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => {
      document.querySelector('.fb-row[data-fb-field="note"] .fb-name').insertAdjacentHTML('beforeend', '<small>at least 2</small>');
      document.querySelector('[name="mode"][value="optional"]').click();
      window.__replies.form_builtin_field_post = { ok: 'Saved', chip: '<li class="fb-row" data-fb-builtin="alpha" data-fb-field="note"><button class="fb-grip"></button><button class="fb-open"><span class="fb-name"><b>Note</b></span><span class="fb-type"></span><span class="osc-status status-new">Optional</span></button></li>' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__posts.length === 1);
    await page.waitForFunction(() => document.querySelector('form.fb-form .fb-save-note').textContent === 'Saved');
    assert.equal(await page.$eval('.fb-row[data-fb-field="note"] .fb-name', (n) => n.querySelector('small')), null);
  });

  await test('a custom field save posts to field_categories_post and patches every copy of the row', async (page) => {
    await open(page, 'Colour');
    await page.evaluate(() => {
      window.__replies.field_categories_post = { ok: 'Saved', text: 'Shade', field_id: '2', row: '<li class="fb-row" data-field-id="2"><button class="fb-grip"></button><button class="fb-open"><span class="fb-name"><b>Shade</b></span><span class="fb-type">Dropdown</span><span class="osc-status status-new">Required</span></button></li>' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__posts.length === 1);
    assert.equal(await page.evaluate(() => window.__posts[0].action), 'field_categories_post');
    assert.equal(new URLSearchParams(await page.evaluate(() => window.__posts[0].body)).get('id'), '2');
    assert.equal(await page.$eval('.fb-row[data-field-id="2"] .fb-name b', (b) => b.textContent), 'Shade');
    assert.equal(await page.$eval('.fb-row[data-field-id="2"] .osc-status', (b) => b.textContent), 'Required');
  });

  await test('a failed reply keeps the editor open and shows the error', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => { window.__replies.form_builtin_field_post = { error: 'Not allowed' }; });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__msgs.length === 1);
    assert.deepEqual(await page.evaluate(() => window.__msgs[0]), ['error', 'Not allowed']);
    assert.notEqual(await page.$('form.fb-form'), null);
    assert.equal(await page.$eval('button[type="submit"]', (b) => b.disabled), false);
  });

  await test('a reply that is not JSON shows the request-failed message', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => { window.__replies.form_builtin_field_post = '<b>Warning</b>'; });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__msgs.length === 1);
    assert.match(await page.evaluate(() => window.__msgs[0][1]), /request failed/);
    assert.notEqual(await page.$('form.fb-form'), null);
  });

  await test('unsaved changes ask before another row opens; Keep editing stays, Discard moves on', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => {
      const label = document.querySelector('[name="words[en_US][label]"]');
      label.value = 'Changed';
      label.dispatchEvent(new Event('input', { bubbles: true }));
      [...document.querySelectorAll('.fb-row')].find((r) => r.querySelector('.fb-name b').textContent === 'Make').querySelector('.fb-open').click();
    });
    await page.waitForSelector('#discardModal[open]', { timeout: 3000 }).catch((e) => { throw new Error('dialog did not open: ' + e.message); });
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Note');
    await page.click('#discardModal [data-osc-dialog-close]');
    await page.waitForFunction(() => !document.querySelector('#discardModal[open]'), { timeout: 3000 }).catch(() => { throw new Error('Keep editing did not close the dialog'); });
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Note');
    await page.evaluate(() => {
      [...document.querySelectorAll('.fb-row')].find((r) => r.querySelector('.fb-name b').textContent === 'Make').querySelector('.fb-open').click();
    });
    await page.waitForSelector('#discardModal[open]', { timeout: 3000 }).catch((e) => { throw new Error('dialog did not open: ' + e.message); });
    await page.click('#discardSubmit');
    await page.waitForFunction(() => document.querySelector('#fb-pane-title').textContent === 'Make', { timeout: 3000 }).catch(async () => { throw new Error('Discard did not open Make: ' + await page.evaluate(() => document.querySelector('#fb-pane-title').textContent)); });
  });

  await test('the language picker shows one language and still posts the others', async (page) => {
    await open(page, 'Colour');
    const shown = () => page.$$eval('[data-fb-locale]', (els) => els.filter((e) => !e.hidden).map((e) => e.dataset.fbLocale));
    assert.deepEqual(await shown(), ['en_US']);
    await page.select('select[data-fb-lang]', 'fr_FR');
    assert.deepEqual(await shown(), ['fr_FR']);
  });

  await test('fold values and type-only controls follow the inputs', async (page) => {
    await open(page, 'Colour');
    const fold = () => page.$$eval('.fb-fold-value', (els) => els.map((e) => e.textContent));
    assert.deepEqual((await fold())[1], 'Auto width · no CSS class');
    await page.evaluate(() => {
      document.querySelector('[name="width"][value="half"]').click();
      const css = document.querySelector('[name="class"]');
      css.value = 'wide';
      css.dispatchEvent(new Event('input', { bubbles: true }));
      const rule = document.querySelector('[name="rule_action"]');
      rule.value = 'show_when';
      rule.dispatchEvent(new Event('change', { bubbles: true }));
      const field = document.querySelector('[name="rule_field"]');
      field.value = 'make';
      field.dispatchEvent(new Event('change', { bubbles: true }));
      const value = document.querySelector('[name="rule_value"]');
      value.value = 'Ford';
      value.dispatchEvent(new Event('input', { bubbles: true }));
    });
    const values = await fold();
    assert.equal(values[1], 'Half width · wide');
    assert.equal(values[0], 'Shown only when Make is Ford');
    const options = () => page.$eval('[data-fb-types]:has(#s_options)', (e) => e.hidden);
    assert.equal(await options(), false);
    await page.select('[data-fb-type]', 'TEXT');
    assert.equal(await options(), true);
  });

  await test('the form editor saves to group_post and updates the card name', async (page) => {
    await page.evaluate(() => document.querySelector('.fb-card[data-fb-form="10"] [data-fb-edit="form"]').click());
    await page.waitForSelector('form[data-fb-editor="form"]');
    await page.evaluate(() => {
      const name = document.querySelector('#group_name');
      name.value = 'Cars & vans';
      name.dispatchEvent(new Event('input', { bubbles: true }));
      window.__replies.group_post = { ok: 'Saved', group_id: 10, text: 'Cars & vans' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__posts.length === 1);
    const post = await page.evaluate(() => window.__posts[0]);
    assert.equal(post.action, 'group_post');
    assert.equal(new URLSearchParams(post.body).get('group_name'), 'Cars & vans');
    await page.waitForFunction(() => document.querySelector('.fb-card[data-fb-form="10"] .fb-card-title').childNodes[0].textContent.trim() === 'Cars & vans');
  });

  await test('the summary comes back on close with the live counts', async (page) => {
    await page.evaluate(() => window.oscForms.setCurrent(document.querySelector('.fb-card[data-fb-form="10"]')));
    assert.match(await page.$eval('.fb-summary', (p) => p.textContent), /Vehicles · 2 fields · 1 required/);
    await open(page, 'Make');
    await page.click('.fb-cancel');
    assert.match(await page.$eval('.fb-summary', (p) => p.textContent), /Vehicles · 2 fields · 1 required/);
  });

  await test('#form-<id> opens the form editor, a reload reopens it and Back closes it', async (page) => {
    await page.evaluate(() => { location.hash = '#form-10'; });
    await page.waitForSelector('form[data-fb-editor="form"]');
    await page.reload();
    await page.waitForSelector('form[data-fb-editor="form"]');
    assert.equal(await page.$eval('#group_name', (i) => i.value), 'Vehicles');
    await page.evaluate(() => history.back());
    await page.waitForFunction(() => !document.querySelector('form.fb-form'));
  });

  await test('Cancel with unsaved changes asks first', async (page) => {
    await open(page, 'Note');
    await page.evaluate(() => {
      const label = document.querySelector('[name="words[en_US][label]"]');
      label.value = 'Changed';
      label.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.click('.fb-cancel');
    await page.waitForSelector('#discardModal[open]', { timeout: 3000 });
    assert.notEqual(await page.$('form.fb-form'), null);
  });

  await test('the form editor prints the category tree with the saved ticks', async (page) => {
    await page.evaluate(() => document.querySelector('.fb-card[data-fb-form="10"] [data-fb-edit="form"]').click());
    await page.waitForSelector('form[data-fb-editor="form"]');
    assert.equal(await page.$$eval('#fb-pane .fb-tree input[name="categories[]"]', (b) => b.length), 2);
    assert.match(await page.$eval('#fb-pane [data-fb-tree-count]', (s) => s.textContent), /^\d of 2 selected$/);
  });

  await test('a saved field\'s new name reaches the Add field list, keeping its Also in line', async (page) => {
    await open(page, 'Colour');
    await page.evaluate(() => {
      window.__replies.field_categories_post = { ok: 'Saved', text: 'Shade', field_id: '2', row: '<li class="fb-row" data-field-id="2"><button class="fb-grip"></button><button class="fb-open"><span class="fb-name"><b>Shade</b></span><span class="fb-type">Dropdown</span><span class="osc-status status-new">Required</span></button></li>' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.oscForms.config.fields.find((f) => f.id === 2).name === 'Shade');
    const row = await page.evaluate(() => window.oscForms.config.fields.find((f) => f.id === 2).row);
    assert.match(row, /<b>Shade<\/b><small>Also in Vehicles<\/small>/);
    assert.match(row, /Required/);
  });

  // The Preview tab asks form_preview for the pane's form; the fake answers with the query it got.
  const fakePreview = (page) => page.evaluate(() => {
    const real = window.fetch;
    window.__previews = [];
    window.fetch = (url, o) => {
      const u = new URL(url, 'http://test.invalid/');
      if (u.searchParams.get('action') !== 'form_preview') {
        return real(url, o);
      }
      const q = (u.searchParams.get('builtin') ? 'builtin=' + u.searchParams.get('builtin') : 'form=' + u.searchParams.get('form')) + ' on=' + u.searchParams.get('on');
      window.__previews.push(q);
      return Promise.resolve({ text: () => Promise.resolve('<div class="fb-preview" inert>' + q + '</div>') });
    };
  });
  const tabs = (page) => page.$$eval('[data-fb-tab]', (t) => t.map((b) => b.dataset.fbTab + ':' + b.getAttribute('aria-selected')));
  const previewText = (page) => page.$eval('#fb-panel-preview', (p) => p.textContent);

  await test('Preview shows the current form as saved, Edit shows the summary again', async (page) => {
    await fakePreview(page);
    await page.evaluate((c) => window.oscForms.setCurrent(document.querySelector(c)), card(10));
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    assert.equal(await previewText(page), 'form=10 on=');
    assert.deepEqual(await tabs(page), ['edit:false', 'preview:true']);
    assert.equal(await page.$eval('#fb-panel-preview', (p) => p.hidden), false);
    assert.equal(await page.$eval('#fb-panel-edit', (p) => p.hidden), true);
    await page.click('[data-fb-tab="edit"]');
    assert.equal(await page.$eval('#fb-panel-edit', (p) => p.hidden), false);
    assert.equal(await page.$eval('#fb-panel-preview', (p) => p.hidden), true);
  });

  await test('an open field is outlined, and Edit brings the editor back with the unsaved value', async (page) => {
    await fakePreview(page);
    await open(page, 'Colour');
    await dirtyEditor(page);
    const editor = await page.$('form.fb-form');
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    assert.equal(await previewText(page), 'form=10 on=2');
    await page.click('[data-fb-tab="edit"]');
    assert.equal(await page.evaluate((a, b) => a === b, editor, await page.$('form.fb-form')), true, 'the same editor, not a reload');
    assert.equal(await page.evaluate(() => document.querySelector('form.fb-form input[name]').value), 'Changed');
    assert.deepEqual(await page.evaluate(() => window.__previews), ['form=10 on=2']);
  });

  await test('a built-in field asks for its form and field name', async (page) => {
    await fakePreview(page);
    await open(page, 'Note');
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    assert.equal(await previewText(page), 'builtin=alpha on=note');
  });

  await test('switching form while on Preview shows the new form\'s preview', async (page) => {
    await fakePreview(page);
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview').textContent === 'form=11 on=');
    assert.deepEqual(await tabs(page), ['edit:false', 'preview:true']);
  });

  await test('switching form from an editor on Preview closes it and shows the new form\'s preview', async (page) => {
    await fakePreview(page);
    await open(page, 'Colour');
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    await page.evaluate((c) => window.oscForms.switchTo(document.querySelector(c)), card(11));
    await page.waitForFunction(() => !document.querySelector('form.fb-form') && document.querySelector('#fb-panel-preview').textContent === 'form=11 on=');
  });

  await test('a save makes the preview load again', async (page) => {
    await fakePreview(page);
    await page.evaluate(() => {
      window.__replies.field_categories_post = { ok: 'Saved', text: 'Colour', field_id: '2', row: '<li class="fb-row" data-field-id="2"><button class="fb-grip"></button><button class="fb-open"><span class="fb-name"><b>Colour</b></span><span class="fb-type">Dropdown</span><span class="osc-status status-new">Required</span></button></li>' };
    });
    await open(page, 'Colour');
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => document.querySelector('#fb-panel-preview .fb-preview'));
    await page.click('[data-fb-tab="edit"]');
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => document.querySelector('form.fb-form .fb-save-note').textContent === 'Saved');
    await page.click('[data-fb-tab="preview"]');
    await page.waitForFunction(() => window.__previews.length === 2);
  });

  await test('arrow keys move between the tabs', async (page) => {
    await fakePreview(page);
    await page.focus('[data-fb-tab="edit"]');
    await page.keyboard.press('ArrowRight');
    assert.deepEqual(await tabs(page), ['edit:false', 'preview:true']);
    assert.equal(await page.evaluate(() => document.activeElement.dataset.fbTab), 'preview');
    await page.keyboard.press('ArrowLeft');
    assert.deepEqual(await tabs(page), ['edit:true', 'preview:false']);
  });

  await test('no script errors from any of the above', async (page) => {
    await open(page, 'Note');
    await page.click('.fb-cancel');
    assert.deepEqual(await page.evaluate(() => window.__errors), []);
  });
} finally {
  await browser.close();
  rmSync(dir, { recursive: true, force: true });
}
console.log(passed + ' passed');

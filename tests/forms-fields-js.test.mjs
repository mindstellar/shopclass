// Forms > All fields: oc-admin/themes/modern/js/forms-fields.js with forms.js in headless Chrome on the real page
// (tests/lib/forms-browser.php) and a fake fetch. Use: node tests/forms-fields-js.test.mjs
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';

const root = new URL('..', import.meta.url).pathname;
const pcDir = process.env.PUPPETEER_CORE || join(root, 'node_modules/puppeteer-core');
const chrome = ['/opt/google/chrome/chrome', process.env.CHROME].find((c) => c && existsSync(c));
if (!chrome || !existsSync(join(pcDir, 'lib/puppeteer/puppeteer-core.js'))) {
  console.log('skipped: no Chrome or puppeteer-core');
  process.exit(0);
}

const dir = mkdtempSync(join(tmpdir(), 'forms-fields-'));
const pageFile = join(dir, 'page.html');
execFileSync('php', [join(root, 'tests/lib/forms-page-file.php'), pageFile, '', 'fields']);

const { default: puppeteer } = await import(join(pcDir, 'lib/puppeteer/puppeteer-core.js'));
const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox', '--disable-gpu', '--allow-file-access-from-files'] });
let passed = 0;
const test = async (name, fn) => {
  const page = await browser.newPage();
  await page.setViewport({ width: 1440, height: 900 });
  await page.goto('file://' + pageFile);
  try {
    await fn(page);
    assert.deepEqual(await page.evaluate(() => window.__errors), [], 'no script errors');
    passed++;
    console.log('ok   ' + name);
  } catch (e) {
    console.log('FAIL ' + name + '\n' + e.message);
    process.exitCode = 1;
  } finally {
    await page.close();
  }
};
const visible = (page) => page.$$eval('tbody tr[data-field-id]:not([hidden]) .fb-table-open', (b) => b.map((e) => e.textContent));
const type = async (page, text) => {
  await page.type('#fb-fields-search', text);
};

try {
  await test('Show "In no form" leaves the field that is in no form', async (page) => {
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Spare']);
    await page.select('#fb-fields-show', 'none');
    assert.deepEqual(await visible(page), ['Spare']);
    await page.select('#fb-fields-show', 'filter');
    assert.deepEqual(await visible(page), ['Make']);
  });

  await test('search narrows the rows and says when nothing matches', async (page) => {
    await type(page, 'col');
    assert.deepEqual(await visible(page), ['Colour']);
    assert.equal(await page.$eval('#fb-fields-empty', (p) => p.hidden), true);
    await page.type('#fb-fields-search', 'zzz');
    assert.deepEqual(await visible(page), []);
    assert.equal(await page.$eval('#fb-fields-empty', (p) => p.hidden), false);
  });

  await test('the page head search finds fields by name or form', async (page) => {
    await page.type('#fb-search', 'boats');
    assert.deepEqual(await visible(page), ['Make']);
    assert.equal(await page.$eval('#fb-fields-search', (i) => i.value), 'boats');
  });

  await test('search and Show work together', async (page) => {
    await type(page, 'spa');
    await page.select('#fb-fields-show', 'filter');
    assert.deepEqual(await visible(page), []);
  });

  await test('a name opens the field editor with no form and no Preview tab', async (page) => {
    await page.click('tr[data-field-id="2"] .fb-table-open');
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Colour');
    assert.equal(await page.$('[data-fb-remove-field]'), null);
    assert.equal(await page.$('[data-fb-tab]'), null);
    assert.equal(await page.evaluate(() => location.hash), '#field-2');
  });

  await test('Cancel closes the editor and brings the summary back, focus on the name', async (page) => {
    await page.click('tr[data-field-id="2"] .fb-table-open');
    await page.waitForSelector('form[data-fb-editor="field"]');
    await page.click('.fb-cancel');
    assert.equal(await page.$('form.fb-form'), null);
    assert.match(await page.$eval('.fb-summary', (p) => p.textContent), /^3 fields/);
    assert.equal(await page.evaluate(() => document.activeElement.closest('tr').dataset.fieldId), '2');
  });

  await test('saving a new name, type and filter updates that row', async (page) => {
    await page.click('tr[data-field-id="2"] .fb-table-open');
    await page.waitForSelector('form[data-fb-editor="field"]');
    await page.evaluate(() => {
      document.querySelector('#fb_name_en_US').value = 'Shade';
      document.querySelector('#fb_name_en_US').dispatchEvent(new Event('input', { bubbles: true }));
      document.querySelector('[name="field_searchable"]').checked = true;
      window.__replies.field_categories_post = { ok: 'Saved', text: 'Shade', field_id: '2', type_label: 'Radio buttons', filter: true, row: '<li class="fb-row" data-field-id="2"><button class="fb-open"><span class="fb-name"><b>Shade</b></span><span class="fb-type">Radio buttons</span><span class="osc-status status-new">Optional</span></button></li>' };
    });
    await page.click('button[type="submit"]');
    await page.waitForFunction(() => window.__posts.length === 1);
    const row = await page.$eval('tr[data-field-id="2"]', (r) => ({ cells: [...r.children].map((c) => c.textContent.trim()), filter: r.dataset.fbFilter }));
    assert.deepEqual(row.cells.slice(0, 2), ['Shade', 'Radio buttons']);
    assert.equal(row.cells[3], 'Yes');
    assert.equal(row.filter, '1');
    await page.select('#fb-fields-show', 'filter');
    assert.deepEqual(await visible(page), ['Make', 'Shade']);
  });

  await test('Delete everywhere asks, posts delete_field and reloads', async (page) => {
    await page.click('tr[data-field-id="3"] .fb-table-open');
    await page.waitForSelector('[data-fb-delete-field]');
    await page.click('[data-fb-delete-field]');
    await page.waitForSelector('#deleteModal[open]');
    await page.evaluate(() => { window.__replies.delete_field = { ok: 'Deleted' }; });
    await page.click('#deleteSubmit');
    await page.waitForFunction(() => window.__posts.length === 1);
    const post = await page.evaluate(() => window.__posts[0]);
    assert.equal(post.action, 'delete_field');
    assert.equal(post.body, "id=3");
  });
} finally {
  await browser.close();
}
console.log(passed + ' passed');

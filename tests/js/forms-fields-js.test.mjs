// Forms > All fields: oc-admin/themes/modern/js/forms-fields.js with forms.js in headless Chrome on the real page
// (tests/lib/forms-browser.php) and a fake fetch. Use: node tests/js/forms-fields-js.test.mjs
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';
import { launchChrome } from '../lib/chrome.mjs';

const root = new URL('../..', import.meta.url).pathname;
const browser = await launchChrome(['--disable-gpu', '--allow-file-access-from-files']);
const dir = mkdtempSync(join(tmpdir(), 'forms-fields-'));
const pageFile = join(dir, 'page.html');
const emptyFile = join(dir, 'empty.html');
execFileSync('php', [join(root, 'tests/lib/forms-page-file.php'), pageFile, '', 'fields']);
execFileSync('php', [join(root, 'tests/lib/forms-page-file.php'), emptyFile, '', 'fields', 'empty']);

let passed = 0;
const test = async (name, fn, width = 1440, file = pageFile) => {
  const page = await browser.newPage();
  await page.setViewport({ width, height: 900 });
  await page.goto('file://' + file);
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
const ADD = '.fb-head-actions [data-fb-add]';
const roof = { error: 0, field_id: 40, field_name: 'Roof', field_type: 'NUMBER', type_label: 'Number' };
// Sets the answer to add_field and gives the new field an editor to open.
const reply = (page, answer) => page.evaluate((a) => {
  window.__replies.add_field = a;
  window.__editors['field_categories_iframe|||40'] = window.__editors['field_categories_iframe|||3'].replaceAll('Spare', 'Roof');
}, answer);
const create = async (page, name = 'Roof') => {
  await page.click(ADD);
  await page.type('.fb-pop input', name);
  await page.click('.fb-pop [data-fb-type="NUMBER"]');
};
const popOpen = (page) => page.$eval('.fb-pop', (p) => !p.hidden);
const focusIsAdd = (page) => page.evaluate(() => document.activeElement.hasAttribute('data-fb-add'));
// The token the page was drawn with; a page without one fails here.
const pageToken = async (page) => {
  const token = await page.$eval('#fb-config', (c) => new URLSearchParams(JSON.parse(c.textContent).csrf).get('CSRFToken'));
  assert.match(String(token), /^[0-9a-f]{64}$/);
  return token;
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

  await test('search also finds the fields of a form by its name', async (page) => {
    await type(page, 'boats');
    assert.deepEqual(await visible(page), ['Make']);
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

  await test('Add field opens the popover with a name and the types only, and closes again', async (page) => {
    await page.click(ADD);
    assert.equal(await popOpen(page), true);
    assert.equal(await page.$eval(ADD, (b) => b.getAttribute('aria-expanded')), 'true');
    assert.equal(await page.evaluate(() => document.activeElement === document.querySelector('.fb-pop input')), true);
    assert.equal(await page.$$eval('.fb-pop .fb-pop-title', (t) => t.length), 1);
    assert.equal(await page.$('.fb-pop .fb-reuse'), null);
    await page.click('.fb-intro');
    assert.equal(await popOpen(page), false);
    await page.click(ADD);
    await page.click(ADD);
    assert.equal(await popOpen(page), false);
  });

  await test('creating a field adds its row, updates every count and opens the editor', async (page) => {
    await reply(page, roof);
    await create(page);
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.deepEqual(await page.evaluate(() => window.__posts), [{ action: 'add_field', body: 's_name=Roof&field_type=NUMBER', csrf: await pageToken(page) }]);
    assert.equal(await popOpen(page), false);
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Roof');
    assert.equal(await page.evaluate(() => location.hash), '#field-40');
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Spare', 'Roof']);
    assert.deepEqual(await page.$eval('tr[data-field-id="40"]', (r) => [...r.children].map((c) => c.textContent.trim())), ['Roof', 'Number', 'In no form', '—']);
    assert.deepEqual(await page.$$eval('#fb-fields-show option', (o) => o.map((e) => e.textContent)), ['All fields (4)', 'In no form (2)', 'Search filters (1)']);
    assert.deepEqual(await page.$$eval('.osc-tabnav [aria-current] .osc-count, .fb-nav-more .osc-count', (c) => c.map((e) => e.textContent)), ['4', '4']);
    await page.select('#fb-fields-show', 'none');
    assert.deepEqual(await visible(page), ['Spare', 'Roof']);
    await page.click('.fb-cancel');
    assert.equal(await page.$eval('.fb-summary', (p) => p.textContent), '4 fields · 2 in a form · 2 in no form · 1 search filter');
    assert.deepEqual(await page.$$eval('#fb-pane .fb-chips li', (l) => l.map((e) => e.textContent)), ['Spare', 'Roof']);
    assert.equal(await page.evaluate(() => document.activeElement.closest('tr').dataset.fieldId), '40', 'focus goes to the new row');
  });

  await test('a new field goes before fields an older version put in order, as after a reload', async (page) => {
    await reply(page, roof);
    await page.$eval('tr[data-field-id="3"]', (r) => { r.dataset.fbPosition = '7'; });
    await create(page);
    await page.waitForSelector('tr[data-field-id="40"]');
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Roof', 'Spare']);
  });

  await test('a new field shows even when a search or Show would hide it', async (page) => {
    await reply(page, roof);
    await type(page, 'col');
    await page.select('#fb-fields-show', 'filter');
    await create(page);
    await page.waitForSelector('tr[data-field-id="40"]');
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Spare', 'Roof']);
    assert.deepEqual(await page.evaluate(() => ['fb-fields-search', 'fb-fields-show'].map((id) => document.getElementById(id).value)), ['', 'all']);
  });

  await test('the first field of a site replaces "No fields yet."', async (page) => {
    await reply(page, roof);
    await create(page);
    await page.waitForSelector('tr[data-field-id="40"]');
    assert.deepEqual(await visible(page), ['Roof']);
    assert.deepEqual(await page.evaluate(() => [document.querySelector('.fb-table-wrap').hidden, document.getElementById('fb-fields-none').hidden]), [false, true]);
    await page.waitForSelector('form[data-fb-editor="field"]');
    await page.click('.fb-cancel');
    assert.deepEqual(await page.$$eval('#fb-pane .fb-sec .fb-quiet, #fb-pane .fb-chips li', (l) => l.filter((e) => e.offsetParent).map((e) => e.textContent)), ['These show on no listing.', 'Roof']);
  }, 1440, emptyFile);

  await test('a refused name keeps the popover open with the message', async (page) => {
    await reply(page, { error: 1, msg: 'Sorry, you already have a field with that name' });
    await create(page, 'Make');
    await page.waitForSelector('.fb-pop-error:not([hidden])');
    assert.equal(await page.$eval('.fb-pop-error', (p) => p.textContent), 'Sorry, you already have a field with that name');
    assert.equal(await popOpen(page), true);
    assert.equal(await page.evaluate(() => document.activeElement.value), 'Make');
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Spare']);
  });

  await test('no name asks for one, a lost connection says so, and the popover is locked while it waits', async (page) => {
    await page.click(ADD);
    await page.click('.fb-pop [data-fb-type="NUMBER"]');
    assert.equal(await page.$eval('.fb-pop-error', (p) => !p.hidden && p.textContent !== ''), true);
    assert.equal(await page.evaluate(() => window.__posts.length), 0);
    await page.type('.fb-pop input', 'Roof');
    await reply(page, 'reject');
    await page.click('.fb-pop [data-fb-type="NUMBER"]');
    await page.waitForSelector('.fb-pop-error:not([hidden])');
    await reply(page, 'hold');
    await page.click('.fb-pop [data-fb-type="NUMBER"]');
    const locked = () => page.$$eval('.fb-pop input, .fb-pop button', (all) => all.filter((el) => el.disabled).length / all.length);
    assert.equal(await locked(), 1);
    await page.evaluate((a) => window.__release(a), roof);
    await page.waitForSelector('tr[data-field-id="40"]');
    assert.equal(await locked(), 0);
  });

  await test('the whole path works from the keyboard, and Escape gives focus back', async (page) => {
    await reply(page, roof);
    await page.focus(ADD);
    await page.keyboard.press('Enter');
    await page.keyboard.press('Escape');
    assert.equal(await popOpen(page), false);
    assert.equal(await focusIsAdd(page), true);
    await page.keyboard.press('Enter');
    await page.keyboard.type('Rof');
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.type('o');
    assert.equal(await page.$eval('.fb-pop input', (i) => i.value), 'Roof', 'Left moves inside the name');
    const at = () => page.evaluate(() => [...document.querySelectorAll('.fb-pop .fb-type-btn')].indexOf(document.activeElement));
    await page.keyboard.press('ArrowDown');
    assert.equal(await at(), 0);
    await page.keyboard.press('ArrowRight');
    assert.equal(await at(), 1);
    const last = await page.$$eval('.fb-pop .fb-type-btn', (b) => b.length - 1);
    await page.keyboard.down('Shift');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.up('Shift');
    assert.equal(await at(), last, 'Tab stays inside the popover');
    await page.keyboard.press('ArrowDown');
    assert.equal(await at(), last, 'Down stops at the last row');
    const picked = await page.evaluate(() => document.activeElement.dataset.fbType);
    await page.keyboard.press('Enter');
    await page.waitForSelector('form[data-fb-editor="field"]');
    assert.equal(await page.evaluate(() => window.__posts[0].body), 's_name=Roof&field_type=' + picked);
  });

  await test('with unsaved changes the new field is kept, and the editor asks before it opens', async (page) => {
    await reply(page, roof);
    await page.click('tr[data-field-id="2"] .fb-table-open');
    await page.waitForSelector('form[data-fb-editor="field"]');
    await page.type('#fb_name_en_US', 'x');
    await create(page);
    await page.waitForSelector('#discardModal[open]');
    assert.equal(await page.$eval('#fb-pane-title', (h) => h.textContent), 'Colour');
    assert.deepEqual(await visible(page), ['Make', 'Colour', 'Spare', 'Roof']);
    await page.click('#discardSubmit');
    await page.waitForFunction(() => document.querySelector('#fb-pane-title').textContent === 'Roof');
  });

  for (const width of [1440, 390]) {
    await test('at ' + width + ' the popover is all on screen, on the side with room', async (page) => {
      const place = async (top) => {
        await page.evaluate((y) => {
          document.body.style.paddingBlock = '1200px';
          window.scrollBy({ top: document.querySelector('.fb-head-actions [data-fb-add]').getBoundingClientRect().top - y, behavior: 'instant' });
        }, top);
        await page.click(ADD);
        const r = await page.evaluate(() => {
          const pop = document.querySelector('.fb-pop').getBoundingClientRect();
          const button = document.querySelector('.fb-head-actions [data-fb-add]').getBoundingClientRect();
          return { side: pop.top >= button.bottom ? 'below' : pop.bottom <= button.top ? 'above' : 'over', inside: pop.left >= 0 && pop.right <= document.documentElement.clientWidth && pop.top >= 0 && pop.bottom <= innerHeight, end: Math.round(pop.right - button.right) };
        });
        await page.click(ADD);
        return r;
      };
      assert.deepEqual(await place(150), { side: 'below', inside: true, end: 0 });
      assert.deepEqual(await place(800), { side: 'above', inside: true, end: 0 });
      await page.click(ADD);
      const look = await page.evaluate(() => ({
        inset: parseFloat(getComputedStyle(document.querySelector('.fb-pop-title')).paddingInlineStart) > 4,
        border: parseFloat(getComputedStyle(document.querySelector('.fb-type-btn')).borderTopWidth) > 0,
        cut: [...document.querySelectorAll('.fb-type-btn span')].filter((el) => el.scrollWidth > el.clientWidth + 1).map((el) => el.textContent),
      }));
      assert.deepEqual(look, { inset: true, border: true, cut: [] }, 'it looks as it does in a form');
    }, width);
  }
} finally {
  await browser.close();
}
console.log(passed + ' passed');

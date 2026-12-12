// Reordering Customise rows (customise.js) in headless Chrome: drag by the grip with a mouse and with touch,
// and the arrow keys. The order that saves is read from the draft post. Use: node tests/js/customise-drag-js.test.mjs
import assert from 'node:assert/strict';
import { launchChrome } from '../lib/chrome.mjs';

const root = new URL('../../', import.meta.url).pathname;
const js = (dir, f) => root + dir + f;
const ids = ['cz', 'cz-state', 'cz-rows', 'cz-other', 'cz-add', 'cz-tiles', 'cz-tiles-close', 'cz-list-view', 'cz-field-view', 'cz-back',
  'cz-section', 'cz-look', 'cz-look-open', 'cz-empty', 'cz-section-title', 'cz-section-type', 'cz-section-desc', 'cz-name',
  'cz-section-fields', 'cz-status', 'cz-discard', 'cz-frame', 'cz-preview', 'cz-publish', 'cz-discard-confirm'];

const state = {
  i18n: { move: 'Move %s', saving: 'Saving', saved: 'Saved', kept: 'Kept', clean: 'Clean' },
  urls: { draft: '/draft', publish: '/pub', discard: '/disc' },
  preview_url: 'about:blank', updated_at: 0, moderator: false,
  types: { 'a.hero': { label: 'Hero' } },
  locations: { home: { preview_url: 'about:blank', other: 0, types: [], rows: ['Hero', 'Promise', 'Footer'].map((d, i) => ({
    ref: 'r' + i, id: i + 1, key: 'k' + i, type: 'a.hero', description: d, enabled: true, locked: i === 1, config: {} })) } },
};

const html = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><body>
<style>.cz-grip{display:block;width:44px;height:44px;touch-action:none}.cz-row{display:flex;height:48px;margin:0}ol{padding:0;list-style:none}</style>
<div id="cz"><div id="cz-list-view"><ol id="cz-rows"></ol></div><div id="cz-field-view"></div></div>
<script type="application/json" id="cz-state">${JSON.stringify(state)}</script>
<p id="cz-other"></p><button id="cz-add"></button><div id="cz-tiles"></div><button id="cz-tiles-close"></button><button id="cz-back"></button>
<div id="cz-section"><p id="cz-lock-note"><span></span></p></div><div id="cz-look"></div><button id="cz-look-open"></button><p id="cz-empty"></p>
<p id="cz-section-title"></p><p id="cz-section-type"></p><p id="cz-section-desc"></p><input id="cz-name"><button id="cz-remove"><span></span></button>
<div id="cz-section-fields"></div><span id="cz-status"></span><button id="cz-discard"></button><div id="cz-frame"></div><iframe id="cz-preview"></iframe>
<button id="cz-publish"></button><button id="cz-discard-confirm"></button><template id="cz-type-fields"></template></body>`;

async function run(label, fn, { touch = false } = {}) {
  const browser = await launchChrome();
  try {
    const tab = await browser.newPage();
    if (touch) { await tab.setViewport({ width: 390, height: 800, hasTouch: true, isMobile: true }); }
    else { await tab.setViewport({ width: 1280, height: 800 }); }
    const errors = [];
    tab.on('pageerror', (e) => { errors.push(String(e)); if (process.env.DEBUG) console.log(String(e)); });
    await tab.setRequestInterception(true);
    tab.on('request', (req) => {
      if (req.url().endsWith('/draft')) { req.respond({ status: 200, contentType: 'application/json', body: '{"error":0,"updated_at":1,"locations":{}}' }); }
      else { req.respond({ status: 200, contentType: 'text/html', body: html }); }
    });
    await tab.evaluateOnNewDocument(() => {
      window.posts = [];
      window.osc = { locales: { _default: 'en_US', current: 'en_US', codes: ['en_US'] }, langs: {} };
      const f = window.fetch;
      window.fetch = (url, o) => {
        if (o && o.body instanceof FormData) { window.posts.push(Array.from(o.body.entries()).filter(([k]) => /\[description\]$/.test(k)).map(([, v]) => v)); }
        return f(url, o);
      };
    });
    await tab.goto('http://cz.test/', { waitUntil: 'load' });
    // Runs: the real sortable, osc and ui-osc scripts in the page.
    for (const f of ['oc-includes/assets/sortablejs/Sortable.min.js', 'oc-admin/themes/modern/js/osc.js', 'oc-admin/themes/modern/js/ui-osc.js']) {
      await tab.addScriptTag({ path: root + f }).catch(() => null);
    }
    // Runs: the real customise.js in the page.
    await tab.addScriptTag({ path: js('oc-admin/themes/modern/js/', 'customise.js') });
    await fn(tab);
    assert.deepEqual(errors, [], label + ': no script errors');
  } finally { await browser.close(); }
}

const names = (tab) => tab.$$eval('#cz-rows .cz-row .cz-name', (e) => e.map((n) => n.textContent));
const saved = async (tab) => { await tab.waitForFunction(() => window.posts.length > 0, { timeout: 4000 }); return tab.evaluate(() => window.posts[window.posts.length - 1]); };
const grip = (tab, n) => tab.$$('#cz-rows .cz-grip').then((g) => g[n]);

await run('arrow keys', async (tab) => {
  assert.deepEqual(await names(tab), ['Hero', 'Promise', 'Footer']);
  await (await grip(tab, 0)).focus();
  await tab.keyboard.press('ArrowDown');
  assert.deepEqual(await names(tab), ['Promise', 'Hero', 'Footer']);
  assert.deepEqual(await saved(tab), ['Promise', 'Hero', 'Footer']);
  assert.equal(await tab.evaluate(() => document.activeElement.className), 'cz-grip', 'focus stays on the grip');
});

await run('mouse drag', async (tab) => {
  const g = await (await grip(tab, 0)).boundingBox();
  const last = await (await grip(tab, 2)).boundingBox();
  await tab.mouse.move(g.x + 20, g.y + 20);
  await tab.mouse.down();
  for (let i = 1; i <= 12; i++) { await tab.mouse.move(g.x + 20, g.y + 20 + ((last.y - g.y + 40) * i) / 12); await new Promise((r) => setTimeout(r, 40)); }
  await tab.mouse.up();
  assert.deepEqual(await saved(tab), ['Promise', 'Footer', 'Hero'], 'the dropped order saves');
  assert.deepEqual(await names(tab), ['Promise', 'Footer', 'Hero']);
  await (await grip(tab, 2)).focus();
  await tab.keyboard.press('ArrowUp');
  assert.deepEqual(await names(tab), ['Promise', 'Hero', 'Footer'], 'a drag keeps the list working by keys');
});

await run('touch drag', async (tab) => {
  const g = await (await grip(tab, 0)).boundingBox();
  const last = await (await grip(tab, 2)).boundingBox();
  const x = g.x + 20; const y = g.y + 20;
  await tab.touchscreen.touchStart(x, y);
  await new Promise((r) => setTimeout(r, 400));
  for (let i = 1; i <= 12; i++) { await tab.touchscreen.touchMove(x, y + ((last.y - g.y + 40) * i) / 12); }
  await tab.touchscreen.touchEnd();
  assert.deepEqual(await saved(tab), ['Promise', 'Footer', 'Hero'], 'a long-press drag saves the new order');
}, { touch: true });

console.log('ok');

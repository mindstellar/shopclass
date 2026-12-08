// A small Forms page in headless Chrome with the real forms.js and forms-list.js. A fake fetch records
// each post and answers with the reply a test sets in window.replies. Skips when no Chrome or puppeteer-core.
import { readdirSync, existsSync } from 'node:fs';
import { homedir } from 'node:os';
import { pathToFileURL } from 'node:url';

const root = new URL('../../', import.meta.url).pathname;
const chrome = ['/opt/google/chrome/chrome', '/usr/bin/google-chrome', '/usr/bin/chromium'].find(existsSync);

async function puppeteer() {
  const npx = homedir() + '/.npm/_npx';
  const dir = existsSync(npx) ? readdirSync(npx).map((d) => `${npx}/${d}/node_modules/puppeteer-core/lib/puppeteer/puppeteer-core.js`).find(existsSync) : null;
  return dir ? import(pathToFileURL(dir).href) : null;
}

const row = (attr, name, sub = '') => `<li class="fb-row" ${attr}><button type="button" class="fb-grip" aria-label="Reorder ${name}"></button>`
  + `<button type="button" class="fb-open" aria-expanded="false"><span class="fb-name"><b>${name}</b>${sub ? `<small>${sub}</small>` : ''}</span></button></li>`;
const head = (title, count, extra = '') => `<div class="fb-card-head"><button type="button" class="fb-toggle" aria-expanded="true"></button>`
  + `<div class="fb-card-heading"><h2 class="fb-card-title">${title}<span class="osc-count">${count}</span></h2></div>${extra}</div>`;
const actions = '<div class="fb-card-actions"><span class="fb-save-note"></span><button type="button" data-fb-edit="form" aria-label="More actions for x">...</button></div>';
const add = '<div class="fb-card-foot"><div class="fb-add"><button type="button" data-fb-add aria-haspopup="dialog" aria-expanded="false">Add field</button></div></div>';
const form = (id, title, rows) => `<section class="fb-card" data-fb-form="${id}">${head(title, rows.length, actions)}`
  + `<ul class="fb-rows" id="fb-rows-${id}" data-fb-form="${id}">${rows.map(([fid, n]) => row(`data-field-id="${fid}"`, n)).join('')}</ul>${add}</section>`;

// The category tree as ui.php prints it: Vehicles holds Cars and Boats; Property stands alone.
const treeBox = (id, name, ticked, fold) => `<div class="fb-tree-row">${fold ? '<button type="button" class="fb-tree-fold" aria-expanded="false"></button>' : '<span class="fb-tree-fold"></span>'}`
  + `<label class="fb-check"><input type="checkbox" name="categories[]" value="${id}"${ticked.includes(id) ? ' checked' : ''}><span>${name}</span></label><span class="fb-tree-n"></span></div>`;
export const tree = (ticked = []) => `<div class="fb-tree"><div class="fb-tree-top"><span data-fb-tree-count>${ticked.length} of 4 selected</span><input type="search"></div><ul>`
  + `<li>${treeBox(5, 'Vehicles', ticked, true)}<ul><li>${treeBox(7, 'Cars', ticked)}</li><li>${treeBox(8, 'Boats', ticked)}</li></ul></li>`
  + `<li>${treeBox(6, 'Property', ticked)}</li></ul></div>`;

export const page = (extra = '') => `<!doctype html><meta charset="utf-8"><body>
<input type="search" id="fb-search">
<nav class="fb-nav"><ul>
<li><a class="fb-nav-item" href="#fb-slot-listing" aria-current="true"><span class="fb-nav-name">Listing basics</span><span class="osc-count">5</span></a></li>
<li><a class="fb-nav-item" href="#fb-form-3"><span class="fb-nav-name">Vehicle details</span><span class="osc-count">2</span></a></li>
<li><a class="fb-nav-item" href="#fb-form-4"><span class="fb-nav-name">Property details</span><span class="osc-count">1</span></a></li>
</ul></nav>
<nav class="osc-tabnav-scroll"><ul class="osc-tabnav"><li><a href="#" aria-current="page">Forms <span class="osc-count">3</span></a></li></ul></nav>
<div id="forms-list">
<section class="fb-card is-current" data-fb-slot="listing">${head('Listing basics', 5)}
<ul class="fb-rows" data-fb-slot="listing" data-fb-group="general">${row('data-fb-slot="listing" data-builtin="title"', 'Title')}${row('data-fb-slot="listing" data-builtin="description"', 'Description')}${row('data-fb-slot="listing" data-builtin="price"', 'Price')}</ul>
<ul class="fb-rows" data-fb-slot="listing" data-fb-group="contact">${row('data-fb-slot="listing" data-builtin="email"', 'E-mail')}${row('data-fb-slot="listing" data-builtin="phone"', 'Phone')}</ul></section>
${form(3, 'Vehicle details', [[11, 'Make'], [12, 'Model']])}
${form(4, 'Property details', [[13, 'Bedrooms']])}
</div>
<template id="fb-tpl-card"><section class="fb-card" data-fb-form="__id__">${head('__name__', 0, actions)}<button type="button" class="fb-cats is-none" data-fb-edit="form"><span class="fb-cats-names"></span><span class="fb-cats-more"></span></button><ul class="fb-rows" id="fb-rows-__id__" data-fb-form="__id__"></ul>${add.replace('</div></div>', '</div><p class="fb-quiet">No fields yet.</p></div>')}</section></template>
<aside id="fb-pane"><div data-fb-summary-slot></div></aside>
<template data-fb-summary="slot-listing"><p class="fb-summary">Listing basics</p></template>
<template data-fb-summary="form-3"><p class="fb-summary">Vehicle details</p></template>
<template data-fb-summary="form-4"><p class="fb-summary">Property details</p></template>
<template data-fb-summary="form-0"><p class="fb-summary"></p><section class="fb-sec"><button type="button" data-fb-edit="form" data-fb-form="0">Change</button></section></template>
<template id="fb-tpl-pop"><div class="fb-pop" role="dialog" aria-label="Add a field" hidden><label class="fb-pop-search"><input type="search"></label><p class="fb-pop-error fb-quiet" role="alert" hidden></p><h4 class="fb-pop-title"></h4><div class="fb-types"><button type="button" class="fb-type-btn" data-fb-type="TEXT">Text</button><button type="button" class="fb-type-btn" data-fb-type="NUMBER">Number</button><button type="button" class="fb-type-btn" data-fb-type="DROPDOWN">Dropdown</button></div><h4 class="fb-pop-title"></h4><ul class="fb-reuse"></ul></div></template>
<template id="fb-tpl-row">${row('data-field-id="__id__"', '__name__')}</template>
<template id="fb-tpl-nav"><li><a class="fb-nav-item" href="#fb-form-__id__"><span class="fb-nav-name">__name__<i class="bi bi-exclamation-circle fb-warn" aria-hidden="true"></i><small>Not shown anywhere yet</small></span><span class="osc-count is-zero">0</span></a></li></template>
<script type="application/json" id="fb-config">${JSON.stringify({
  base: 'http://forms.test/', csrf: 'CSRFName=n&CSRFToken=t',
  fields: [
    { id: 11, name: 'Make', type: 'Text', row: row('data-field-id="11"', 'Make') },
    { id: 12, name: 'Model', type: 'Text', row: row('data-field-id="12"', 'Model') },
    { id: 13, name: 'Bedrooms', type: 'Number', row: row('data-field-id="13"', 'Bedrooms') },
    { id: 14, name: 'Warranty', type: 'Dropdown', row: row('data-field-id="14"', 'Warranty') },
  ],
  forms: { 3: 'Vehicle details', 4: 'Property details' },
  catNames: { 5: 'Vehicles', 6: 'Property', 7: 'Cars', 8: 'Boats' },
  strings: { fieldsN: { forms: ['%d field', '%d fields'], idx: '1011111111' },  required: '%d required', ajaxError: 'failed', nameNeeded: 'Give it a name.', saving: 'Saving…', saved: 'Saved', moved: 'Moved to position %1$d of %2$d.', allAdded: 'Every field is already in this form.', addFieldTo: 'Add a field to %s', createNew: 'Create a new field as', createAs: 'Create “%s” as', typeNameFirst: 'Type a name first.', fieldsMatch: { forms: ['%d field matches', '%d fields match'], idx: '1011111111' }, newForm: 'New form', noFields: 'No fields yet.', noMatch: 'Nothing matches.', shownOn: 'Shown on', inForms: 'In %s', notInForm: 'Not in any form', notShown: 'Not shown anywhere yet', treeCount: '%1$d of %2$d selected', treeSome: '%1$d · %2$d selected' },
})}</script>
<dialog id="addDialog"><form id="addDialogForm"><span class="osc-dialog-title-text"></span><input id="addDialogName" name="group_name">${tree()}<p id="addDialogError" hidden></p><button type="submit">Add</button></form></dialog>
<dialog id="discardModal"><button id="discardSubmit">Discard</button><button data-osc-dialog-close>Keep editing</button></dialog>
<dialog id="deleteModal" data-field-id=""><button id="deleteSubmit">Delete</button></dialog>
<dialog id="deleteGroupModal" data-group-id=""><button id="deleteGroupSubmit">Delete</button></dialog>
${extra}
<div id="cf-live"></div>
<script>
window.editorTree = ${JSON.stringify(tree([7]))};
window.posts = []; window.pairs = []; window.said = []; window.paneClosed = 0; window.errors = []; window.edited = []; window.replies = {};
window.osc = { locales: { _default: 'en_US', current: 'en_US', codes: ['en_US'] }, langs: {} };
window.fetch = (url, opts) => {
  const answer = (v) => Promise.resolve({ text: () => Promise.resolve(typeof v === 'string' ? v : JSON.stringify(v)) });
  if (!opts || opts.method !== 'POST') {
    const kind = String(url).includes('group_categories_iframe') ? 'form' : 'field';
    return answer('<form class="fb-form" data-fb-editor="' + kind + '"><div class="fb-pane-head"><h2 id="fb-pane-title" tabindex="-1">x</h2></div><input name="x">' + (kind === 'form' ? window.editorTree : '') + '</form>');
  }
  const action = new URL(url).searchParams.get('action');
  window.posts.push({ action, body: Object.fromEntries(new URLSearchParams(opts.body)) });
  window.pairs.push(Array.from(new URLSearchParams(opts.body)));
  return answer(window.replies[action] || { ok: 'Saved' });
};
document.addEventListener('click', (e) => { const b = e.target.closest('[data-fb-edit], .fb-open'); if (b) { window.edited.push(b.matches('.fb-open') ? 'row-' + b.closest('.fb-row').getAttribute('data-field-id') : b.closest('.fb-card').getAttribute('data-fb-form')); } });
</script></body>`;

// Runs fn({ page, posts, wait }) on the fixture, or reports a skip.
export async function withPage(fn, { storage = null } = {}) {
  const pp = await puppeteer();
  if (!pp || !chrome) { console.log('  (skipped: no Chrome or puppeteer-core)'); return false; }
  const browser = await pp.default.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox'] });
  try {
    const tab = await browser.newPage();
    await tab.setRequestInterception(true);
    tab.on('request', (req) => req.respond({ status: 200, contentType: 'text/html', body: page() }));
    if (storage !== null) { await tab.evaluateOnNewDocument((v) => localStorage.setItem('cf_collapsed_forms', v), storage); }
    await tab.goto('http://forms.test/', { waitUntil: 'load' });
    for (const js of ['osc.js', 'ui-osc.js', 'forms.js']) {
      await tab.addScriptTag({ path: root + 'oc-admin/themes/modern/js/' + js });
    }
    await tab.evaluate(() => {
      window.osc.sortable = () => null;
      window.setJsMessage = (type, text) => window.errors.push(type + ':' + text);
      const forms = window.oscForms;
      const close = forms.close;
      forms.close = () => { window.paneClosed++; close(); };
      const announce = forms.announce;
      forms.announce = (m) => { window.said.push(m); announce(m); };
    });
    await tab.addScriptTag({ path: root + 'oc-admin/themes/modern/js/forms-list.js' });
    const posts = async (n) => { await tab.waitForFunction((k) => window.posts.length >= k, { timeout: 3000 }, n); return tab.evaluate(() => window.posts); };
    await fn({ tab, posts });
  } finally { await browser.close(); }
  return true;
}

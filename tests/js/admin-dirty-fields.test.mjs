import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchChrome} from '../lib/chrome.mjs';

// Runs: Chrome loads Modern's form tracking and inserts category fields after the first edit.
const ui = readFileSync(new URL('../../oc-admin/themes/modern/js/ui-osc.js', import.meta.url), 'utf8');
const browser = await launchChrome();
try {
  const page = await browser.newPage();
  await page.setContent(`<!doctype html><form>
    <input name="title" value="Jacket">
    <div id="plugin-hook"></div>
    <div data-osc-dirty-bar data-osc-dirty-one="One" data-osc-dirty-many="%d">
      <span class="form-actions-status"></span>
    </div>
  </form><script>${ui}</script>`);
  const counts = await page.evaluate(() => {
    const title = document.querySelector('[name=title]');
    const status = document.querySelector('.form-actions-status');
    const log = [];
    function change(input, value) {
      input.value = value;
      input.dispatchEvent(new Event('input', {bubbles: true}));
      log.push(status.textContent);
    }
    change(title, 'Coat');
    const size = document.createElement('input');
    size.name = 'size';
    size.value = 'M';
    document.getElementById('plugin-hook').append(size);
    document.dispatchEvent(new Event('osc:item-fields-loaded'));
    log.push(status.textContent);
    change(size, 'L');
    change(title, 'Jacket');
    change(size, 'M');
    return log;
  });
  assert.deepEqual(counts, ['One', 'One', '2', 'One', '']);
} finally {
  await browser.close();
}

// Exercise the editor with real photo-grid markup and controlled upload responses.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {launchChrome} from '../lib/chrome.mjs';

const grid = execFileSync('php', ['-r', 'require "tests/lib/boot.php"; osc_admin_photo_grid(["cover"=>true,"extensions"=>"jpg"]);'],
    {cwd: new URL('../../', import.meta.url), encoding: 'utf8'});
// Runs: Chrome executes both scripts in the photo grid below.
const script = name => readFileSync(new URL('../../oc-admin/themes/modern/js/' + name + '.js', import.meta.url), 'utf8');
const browser = await launchChrome();
try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent(`<div data-osc-live="polite" role="status"></div>${grid}
        <script>window.osc = {}; ${script('ui-osc')}</script><script>${script('editor')}</script>`);

    const state = await page.evaluate(() => {
        const uploads = [];
        window.XMLHttpRequest = class extends EventTarget {
            upload = new EventTarget();
            open() {}
            send() { uploads.push(this); }
            finish(answer) {
                this.status = 200;
                this.responseText = JSON.stringify(answer);
                this.dispatchEvent(new Event('loadend'));
            }
        };
        const input = document.querySelector('input[type=file]');
        const files = new DataTransfer();
        for (const name of ['one.jpg', 'two.jpg', 'three.jpg']) {
            files.items.add(new File(['abc'], name));
        }
        input.files = files.files;
        input.dispatchEvent(new Event('change'));
        const bar = document.querySelector('.osc-photo-bar');
        const result = {
            role: bar.role,
            label: bar.getAttribute('aria-label'),
            initial: bar.getAttribute('aria-valuenow'),
        };
        const progress = data => uploads[0].upload.dispatchEvent(new ProgressEvent('progress', data));
        progress({lengthComputable: true, loaded: 1, total: 4});
        result.percent = bar.getAttribute('aria-valuenow');
        result.width = bar.firstChild.style.inlineSize;
        progress({lengthComputable: false});
        result.unknown = bar.getAttribute('aria-valuenow');
        result.unknownWidth = bar.firstChild.style.inlineSize;
        const live = document.querySelector('[data-osc-live="polite"]');
        uploads[0].finish({success: true, uploadName: 'a.jpg'});
        uploads[1].finish({success: true, uploadName: 'b.jpg'});
        result.uploaded = live.textContent;
        const third = document.querySelector('[data-label="three.jpg"]');
        third.querySelector('[data-osc-photo-cover]').focus();
        uploads[2].finish({success: false});
        result.failedFocus = document.activeElement === third && !third.querySelector('[data-osc-photo-cover]');
        result.error = document.querySelector('.osc-photo-msg[role=alert]')?.textContent;
        result.bars = document.querySelectorAll('.osc-photo-bar').length;
        const make = document.querySelector('[data-label="two.jpg"] [data-osc-photo-cover]');
        make.focus();
        make.click();
        result.cover = live.textContent;
        result.focused = document.activeElement.dataset.label;
        result.order = Array.from(document.querySelectorAll('[name="ajax_photos[]"]'), el => el.value);
        const remove = document.querySelector('.is-error [data-osc-photo-remove]');
        remove.focus();
        remove.click();
        result.afterRemove = document.activeElement === input;
        return result;
    });
    assert.deepEqual(errors, []);
    assert.equal(state.role, 'progressbar');
    assert.match(state.label, /one\.jpg/);
    assert.equal(state.initial, null);
    assert.equal(state.percent, '25');
    assert.equal(state.width, '25%');
    assert.equal(state.unknown, null);
    assert.equal(state.unknownWidth, '');
    assert.match(state.uploaded, /Uploaded.*two\.jpg/);
    assert.match(state.error, /three\.jpg could not be uploaded/);
    assert.equal(state.bars, 0);
    assert.equal(state.failedFocus, true);
    assert.match(state.cover, /Cover.*two\.jpg/);
    assert.equal(state.focused, 'two.jpg');
    assert.deepEqual(state.order, ['b.jpg', 'a.jpg']);
    assert.equal(state.afterRemove, true);
    console.log('ok   photo progress, completion, failure, cover and focus');
} finally {
    await browser.close();
}

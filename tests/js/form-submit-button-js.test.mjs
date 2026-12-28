// The script Form::validationJs() prints, in Chrome with real clicks against a server that keeps every post.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import test, { after, before } from 'node:test';
import { launchChrome } from '../lib/chrome.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
// Runs: the printed script whole, in the page below.
const printed = (options) => execFileSync('php', ['-r', `
  require 'tests/lib/boot.php';
  class PrintedForm extends Form {
      public static function script(array $o): string { return self::validationJs('item', ['title' => ['required' => true]], ['title' => 'Title?'], $o); }
  }
  echo PrintedForm::script(json_decode($argv[1], true));`, JSON.stringify(options)], { cwd: root, encoding: 'utf8' });
const script = printed({});
const reopening = printed({ reenableAfter: 300 });

let browser;
let server;
let posts = [];
let html = '';
before(async () => {
  browser = await launchChrome();
  server = createServer((req, res) => {
    if (req.method !== 'POST') { res.setHeader('Content-Type', 'text/html'); res.end(html); return; }
    let body = '';
    req.on('data', (c) => { body += c; });
    // No content keeps the page open, so a second click can land.
    req.on('end', () => { posts.push(Object.fromEntries(new URLSearchParams(body))); res.statusCode = 204; res.end(); });
  });
  await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
});
after(async () => { await browser?.close(); server?.close(); });

const pause = (ms) => new Promise((r) => { setTimeout(r, ms); });
const open = async ({ title = 'Coat', js = script, late = '' } = {}) => {
  posts = [];
  html = `<!doctype html><form name="item" method="post"><input name="title" value="${title}">
    <button type="submit" id="save">Save</button>
    <button type="submit" id="approve" name="after_save" value="approve">Save and approve</button></form>
    <script>${js}</script><script>var form = document.querySelector('form'); ${late}</script>`;
  const page = await browser.newPage();
  await page.goto(`http://127.0.0.1:${server.address().port}/`);
  return page;
};

test('the pressed button is sent with its name and value', async () => {
  const page = await open();
  await page.click('#approve');
  await pause(200);
  assert.deepEqual(posts, [{ title: 'Coat', after_save: 'approve' }]);
  assert.deepEqual(await page.$$eval('button', (all) => all.map((b) => b.disabled)), [true, true]);
});

test('a second click on any button sends nothing more', async () => {
  const page = await open();
  await page.click('#approve', { count: 2 });
  await page.click('#save');
  await pause(200);
  assert.equal(posts.length, 1);
});

test('a second submit before the buttons go off sends nothing more', async () => {
  const page = await open();
  const stopped = await page.evaluate(() => {
    const seen = [];
    document.addEventListener('submit', (e) => { seen.push(e.defaultPrevented); });
    document.getElementById('approve').click();
    document.getElementById('approve').click();
    return seen;
  });
  await pause(200);
  assert.deepEqual(stopped, [false, true]);
  assert.equal(posts.length, 1);
});

test('a later script that stops the submit leaves the buttons working, and the next one is sent once', async () => {
  const page = await open({ late: "var held = true; form.addEventListener('submit', function (e) { if (held) { e.preventDefault(); held = false; } });" });
  await page.click('#approve');
  await pause(50);
  assert.equal(posts.length, 0);
  await page.click('#approve', { count: 2 });
  await pause(200);
  assert.deepEqual(posts, [{ title: 'Coat', after_save: 'approve' }]);
});

test('a script that stops the submit and sends the form a moment later is not held back', async () => {
  const page = await open({ late: "var asked = false; form.addEventListener('submit', function (e) { if (!asked) { asked = true; e.preventDefault(); var by = e.submitter; setTimeout(function () { form.requestSubmit(by); }, 30); } });" });
  await page.click('#approve');
  await pause(200);
  assert.deepEqual(posts, [{ title: 'Coat', after_save: 'approve' }]);
});

test('a form with an error is not sent and its buttons stay on', async () => {
  const page = await open({ title: '' });
  await page.click('#approve');
  await pause(50);
  assert.equal(posts.length, 0);
  assert.equal(await page.$eval('#approve', (b) => b.disabled), false);
});

test('with reenableAfter the form can be sent again', async () => {
  const page = await open({ js: reopening });
  await page.click('#approve');
  await pause(500);
  await page.click('#approve');
  await pause(200);
  assert.equal(posts.length, 2);
});

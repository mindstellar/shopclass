// Keeps one headless Chrome open for a PHP test (tests/lib/chrome-session.php) and runs page scripts in it.
// Each stdin line is {script, args}: the script's default export runs as (browserContext, ...args) in a fresh
// context, and its returned text comes back as one line, "@@osc " + JSON {out}. Chrome closes when stdin does.
import { createInterface } from 'node:readline';
import { pathToFileURL } from 'node:url';
import { launchChrome } from './chrome.mjs';

const browser = await launchChrome(['--disable-gpu', '--allow-file-access-from-files', ...process.argv.slice(2)]);
let runs = 0;
for await (const line of createInterface({ input: process.stdin })) {
  const { script, args } = JSON.parse(line);
  const context = await browser.createBrowserContext();
  let out;
  try {
    const { default: run } = await import(pathToFileURL(script).href + '?run=' + ++runs);
    out = String(await run(context, ...args));
  } catch (e) {
    out = String((e && e.stack) || e);
  }
  await context.close().catch(() => {});
  process.stdout.write('@@osc ' + JSON.stringify({ out }) + '\n');
}
await browser.close();

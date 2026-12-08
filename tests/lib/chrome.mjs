// Starts headless Chrome for a browser test, or exits: with a skip note on a developer's machine, as a failure
// when CI is set. PUPPETEER_CORE and CHROME override where each is looked for.
import { existsSync } from 'node:fs';
import { delimiter, join } from 'node:path';
import { pathToFileURL } from 'node:url';

const root = new URL('../../', import.meta.url).pathname;

export async function launchChrome(args = []) {
  const lib = join(process.env.PUPPETEER_CORE || join(root, 'node_modules/puppeteer-core'), 'lib/puppeteer/puppeteer-core.js');
  const dirs = (process.env.PATH || '').split(delimiter);
  const chrome = [process.env.CHROME, '/opt/google/chrome/chrome', 'google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']
    .filter(Boolean)
    .flatMap((c) => (c.includes('/') ? [c] : dirs.map((dir) => join(dir, c))))
    .find((c) => existsSync(c));
  if (!chrome || !existsSync(lib)) {
    console.log((process.env.CI ? 'FAIL' : 'skipped') + ': no Chrome or puppeteer-core');
    process.exit(process.env.CI ? 1 : 0);
  }
  const { default: puppeteer } = await import(pathToFileURL(lib).href);

  return puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox', ...args] });
}

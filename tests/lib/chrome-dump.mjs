// What Chrome's --virtual-time-budget --dump-dom prints, for chrome_session_dump(): once the page starts loading,
// it runs $budget virtual milliseconds (timer waits are skipped, not slept), and its DOM comes back.
// A page that opens a JavaScript dialog or is still running after a real minute returns a note instead.
export default async function (context, file, width, height, budget, timezone) {
  const tab = await context.newPage();
  await tab.setViewport({ width: +width, height: +height });
  if (timezone) {
    await tab.emulateTimezone(timezone);
  }
  let dialog = null;
  tab.on('dialog', (d) => {
    dialog = dialog || d.type() + ': ' + d.message();
    d.dismiss().catch(() => {});
  });
  const cdp = await tab.createCDPSession();
  await cdp.send('Page.navigate', { url: 'file://' + file });
  let timer;
  const expired = new Promise((done) => cdp.once('Emulation.virtualTimeBudgetExpired', () => done(true)));
  await cdp.send('Emulation.setVirtualTimePolicy', { policy: 'pauseIfNetworkFetchesPending', budget: +budget });
  const inTime = await Promise.race([expired, new Promise((done) => { timer = setTimeout(() => done(false), 60000); })]);
  clearTimeout(timer);
  if (dialog) {
    return 'the page opened a JavaScript dialog: ' + dialog;
  }
  return inTime ? tab.evaluate(() => document.documentElement.outerHTML) : 'the page did not finish its virtual time within a minute';
}

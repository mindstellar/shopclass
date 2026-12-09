// Runs a whole admin script (osc.js, ui-osc.js) in a fresh vm context with a page that has no
// elements, and returns the context: ctx.osc and the script's global functions are on it.
// `extra` adds or replaces globals; `extra.document` is merged over the empty page.
import vm from 'node:vm';

export function loadAdminJs(src, extra = {}) {
  const document = {
    readyState: 'complete',
    addEventListener() {},
    querySelector: () => null,
    querySelectorAll: () => [],
    getElementById: () => null,
    documentElement: {},
    body: {},
    createElement: () => ({}),
    ...extra.document,
  };
  const ctx = {
    osc: {},
    console,
    FormData,
    URLSearchParams,
    addEventListener() {},
    matchMedia: () => ({ matches: false, addEventListener() {} }),
    ...extra,
    document,
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(src, ctx);

  return ctx;
}

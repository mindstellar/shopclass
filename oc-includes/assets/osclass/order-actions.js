/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Pay now and Cancel on the order pages. A buyer posts to account/orders, a guest to guest/orders
 * with the link's key; messages go out as an osc:toast event, words come from data-t-* on [data-orders].
 */
(function () {
  'use strict';

  var DEFAULTS = {
    cancelled: 'Cancelled',
    'cancel-ok': 'Order cancelled',
    'cancel-no': 'We could not cancel this order. It may have been paid already.',
    'pay-no': 'We could not start the payment. Try again in a moment.'
  };

  function word(from, name) {
    var box = from && from.closest ? from.closest('[data-orders]') : null;
    if (!box) box = document.querySelector('[data-orders]');
    var v = box ? box.getAttribute('data-t-' + name) : null;
    return v || DEFAULTS[name];
  }

  function say(from, text, type) {
    document.dispatchEvent(new CustomEvent('osc:toast', { detail: { message: text, type: type || 'info' } }));
  }

  function apiConfig() {
    var m = document.querySelector('meta[name="shopclass-api"]');
    if (!m) return null;
    try {
      var d = JSON.parse(m.getAttribute('content') || '');
      return d && d.url && d.token && d.header ? d : null;
    } catch (e) { return null; }
  }

  function guestKey(btn) {
    var box = btn.closest ? btn.closest('[data-guest-key]') : null;
    return box ? box.getAttribute('data-guest-key') || '' : '';
  }

  function orderCall(c, id, action, key) {
    var headers = { Accept: 'application/json' };
    headers[c.header] = c.token;
    var init = { method: 'POST', headers: headers, credentials: 'same-origin' };
    if (key) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify({ key: key });
    }
    return { url: String(c.url).replace(/\/+$/, '') + '/' + (key ? 'guest' : 'account') + '/orders/' + id + '/' + action, init: init };
  }

  /* While the REST API is off (403) a guest's pay or cancel goes as the page's own post to core. */
  function webPost(status, key, action) {
    var f = status === 403 && key ? document.querySelector('form[data-guest-post]') : null;
    if (!f || !f.elements || !f.elements.action) return false;
    f.elements.action.value = action;
    f.submit();
    return true;
  }

  function safeUrl(u) {
    if (typeof u !== 'string' || u === '') return '';
    try {
      var p = new URL(u, location.href);
      return p.protocol === 'http:' || p.protocol === 'https:' ? p.href : '';
    } catch (e) { return ''; }
  }

  function runScripts(box) {
    box.querySelectorAll('script').forEach(function (old) {
      var s = document.createElement('script');
      Array.prototype.forEach.call(old.attributes, function (a) { s.setAttribute(a.name, a.value); });
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    });
  }

  function markCancelled(card, btn) {
    card.setAttribute('data-status', 'cancelled');
    var pill = card.querySelector('[data-status-pill]');
    if (pill) {
      pill.setAttribute('data-status-pill', 'cancelled');
      var label = pill.querySelector('span') || pill;
      label.textContent = word(btn, 'cancelled');
    }
    var track = card.querySelector('[data-track]');
    if (track) track.remove();
    card.querySelectorAll('.order-howto, [data-address], [data-cancel-order], [data-pay-order]').forEach(function (n) { n.remove(); });
    card.dispatchEvent(new CustomEvent('osc:order-cancelled', { bubbles: true }));
  }

  function pay(btn) {
    var id = btn.getAttribute('data-pay-order') || '';
    var c = apiConfig();
    if (!/^\d{1,10}$/.test(id) || !c) { say(btn, word(btn, 'pay-no'), 'error'); return Promise.resolve(); }
    btn.disabled = true;
    var key = guestKey(btn);
    var call = orderCall(c, id, 'pay', key);
    return fetch(call.url, call.init)
      .then(function (r) {
        if (webPost(r.status, key, 'guest_pay')) return null;
        if (!r.ok) throw new Error('status ' + r.status);
        return r.json();
      })
      .then(function (j) {
        if (j === null) return;
        var next = (j && j.next) || null;
        if (next && next.kind === 'redirect') {
          var to = safeUrl(next.payload);
          if (!to) throw new Error('bad redirect');
          location.assign(to);
          return;
        }
        var card = btn.closest('[data-order]');
        var box = card ? card.querySelector('[data-pay-intent]') : null;
        if (!box || !next || next.kind !== 'html' || typeof next.payload !== 'string') throw new Error('no next step');
        box.innerHTML = next.payload; /* the gateway's own markup, printed as given */
        box.hidden = false;
        runScripts(box);
        btn.disabled = false;
      })
      .catch(function () {
        btn.disabled = false;
        say(btn, word(btn, 'pay-no'), 'error');
      });
  }

  function cancel(btn) {
    var id = btn.getAttribute('data-cancel-order') || '';
    if (!/^\d{1,10}$/.test(id)) return Promise.resolve();
    var label = btn.querySelector('span') || btn;

    if (!btn.hasAttribute('data-armed')) {
      btn.setAttribute('data-armed', '');
      btn.setAttribute('data-was', label.textContent);
      label.textContent = btn.getAttribute('data-confirm') || label.textContent;
      setTimeout(function () {
        if (btn.isConnected && btn.hasAttribute('data-armed') && !btn.disabled) {
          btn.removeAttribute('data-armed');
          label.textContent = btn.getAttribute('data-was') || label.textContent;
        }
      }, 5000);
      return Promise.resolve();
    }

    var c = apiConfig();
    if (!c) { say(btn, word(btn, 'cancel-no'), 'error'); return Promise.resolve(); }
    btn.disabled = true;
    var key = guestKey(btn);
    var call = orderCall(c, id, 'cancel', key);
    return fetch(call.url, call.init)
      .then(function (r) {
        if (webPost(r.status, key, 'guest_cancel')) return;
        if (!r.ok) throw new Error('status ' + r.status);
        var card = btn.closest('[data-order]');
        if (card) markCancelled(card, btn);
        say(btn, word(btn, 'cancel-ok'), 'success');
      })
      .catch(function () {
        btn.disabled = false;
        btn.removeAttribute('data-armed');
        label.textContent = btn.getAttribute('data-was') || label.textContent;
        say(btn, word(btn, 'cancel-no'), 'error');
      });
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var payBtn = t.closest('[data-pay-order]');
    if (payBtn) { e.preventDefault(); pay(payBtn); return; }
    var del = t.closest('[data-cancel-order]');
    if (del) { e.preventDefault(); cancel(del); }
  });

  /* Straight from checkout with a gateway that draws its own form: open it now. */
  try {
    var here = new URL(location.href);
    if (here.searchParams.get('pay') === '1') {
      here.searchParams.delete('pay');
      history.replaceState(null, '', here.toString());
      var first = document.querySelector('[data-pay-order]');
      if (first) pay(first);
    }
  } catch (e) { /* the Pay now button still works */ }
})();

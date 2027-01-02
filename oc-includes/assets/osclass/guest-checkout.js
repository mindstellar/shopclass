/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Guest checkout, for the fields osc_billing_guest_checkout_fields() prints in a theme's checkout
 * form. The theme keeps its signed-in path and calls window.oscGuestCheckout:
 *   quote(form, quote)   after each quote, once the gateways are painted: shows the account notice
 *                        and keeps bank transfer off for a refused e-mail; {blocked} hides Place order.
 *   place(form, payload) the signed-in order body; resolves {go: url} or {errors: [{pointer, message}]}.
 * An error marked shown is already on the page; the theme places the rest.
 */
(function () {
  'use strict';

  var KEEP = ['CSRFName', 'CSRFToken', 'cf-turnstile-response', 'g-recaptcha-response'];
  var ANSWERS = ['cf-turnstile-response', 'g-recaptcha-response'];
  var STORE = 'osc-guest-checkout-key';
  // The e-mail core said holds an unpaid bank transfer order, per form; bank transfer stays off while it is typed.
  var banks = [];
  var bound = [];

  function part(form) { return form ? form.querySelector('[data-guest-checkout]') : null; }

  function word(form, name) {
    var p = part(form);
    return (p && p.getAttribute('data-' + name)) || '';
  }

  function emailInput(form) { return form.querySelector('[data-guest-email]'); }

  function emailValue(form) {
    var input = emailInput(form);
    return input ? String(input.value || '').trim() : '';
  }

  function bankFor(form) {
    for (var i = 0; i < banks.length; i++) if (banks[i].form === form) return banks[i];
    return null;
  }

  function showEmailError(form, message) {
    var input = emailInput(form);
    var err = form.querySelector('[data-guest-email-err]');
    if (input) {
      if (message) input.setAttribute('aria-invalid', 'true');
      else input.removeAttribute('aria-invalid');
    }
    if (err) {
      err.textContent = message;
      err.hidden = !message;
    }
    if (message && input && typeof input.focus === 'function') input.focus();
  }

  /* Bank transfer is off while the typed e-mail is the one core refused; another method is picked in its place. */
  function paintBank(form) {
    var bank = form.querySelector('[data-gateways] input[value="offline"]');
    if (!bank) return;
    var held = bankFor(form);
    var off = !!held && held.email === emailValue(form).toLowerCase();
    var label = bank.closest('label');
    var note = label ? label.querySelector('[data-guest-bank-off]') : null;
    if (off) {
      bank.disabled = true;
      bank.setAttribute('data-guest-locked', '');
      if (label) label.setAttribute('aria-disabled', 'true');
      if (label && !note) {
        note = document.createElement('small');
        note.className = 'osc-guest-checkout-bank-off';
        note.setAttribute('data-guest-bank-off', '');
        note.textContent = word(form, 'bank-off');
        label.appendChild(note);
      }
      if (bank.checked) {
        bank.checked = false;
        var others = form.querySelectorAll('[data-gateways] input[type="radio"]');
        for (var i = 0; i < others.length; i++) {
          if (others[i] !== bank && !others[i].disabled) {
            others[i].checked = true;
            others[i].dispatchEvent(new Event('change', { bubbles: true }));
            break;
          }
        }
      }
      return;
    }
    if (bank.hasAttribute('data-guest-locked')) {
      bank.disabled = false;
      bank.removeAttribute('data-guest-locked');
      if (label) label.removeAttribute('aria-disabled');
      if (note) note.remove();
    }
  }

  function bind(form) {
    if (bound.indexOf(form) > -1) return;
    bound.push(form);
    form.addEventListener('input', function (e) {
      if (!e.target || !e.target.hasAttribute || !e.target.hasAttribute('data-guest-email')) return;
      showEmailError(form, '');
      paintBank(form);
    });
  }

  function captchaAnswered(form) {
    var box = form.querySelector('[data-guest-captcha]');
    if (!box || box.hidden) return true;
    var inputs = form.querySelectorAll('input, textarea');
    for (var i = 0; i < inputs.length; i++) {
      if (ANSWERS.indexOf(inputs[i].name) > -1 && typeof inputs[i].value === 'string' && inputs[i].value !== '') return true;
    }
    return false;
  }

  /* A used answer is spent, so a refused post needs a new one. */
  function resetCaptcha() {
    try {
      if (window.turnstile && typeof window.turnstile.reset === 'function') window.turnstile.reset();
      if (window.grecaptcha && typeof window.grecaptcha.reset === 'function') window.grecaptcha.reset();
    } catch (e) { /* the widget draws a new one itself */ }
  }

  /* The signed-in body without the saved-address keys, which a guest has none of. */
  function guestOrder(payload) {
    var out = JSON.parse(JSON.stringify(payload || {}));
    if (out.address) { delete out.address.id; delete out.address.save; }
    return out;
  }

  function newKey() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var bytes = new Uint8Array(16);
    if (window.crypto && typeof window.crypto.getRandomValues === 'function') window.crypto.getRandomValues(bytes);
    else for (var i = 0; i < 16; i++) bytes[i] = Math.floor(Math.random() * 256);
    return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  /* The same order and e-mail reuse their request id, so a retry after a lost answer places one order. */
  function requestId(sig) {
    var key = '';
    try {
      var saved = JSON.parse(window.sessionStorage.getItem(STORE) || 'null');
      if (saved && saved.sig === sig && typeof saved.key === 'string') key = saved.key;
    } catch (e) { /* a new id */ }
    if (!key) {
      key = newKey();
      try { window.sessionStorage.setItem(STORE, JSON.stringify({ sig: sig, key: key })); } catch (e) { /* works without it */ }
    }
    return key;
  }

  function forgetRequestId() {
    try { window.sessionStorage.removeItem(STORE); } catch (e) { /* nothing kept */ }
  }

  /* The gateway's page, else core's order page on this site only; pay=1 opens a gateway's own form there. */
  function target(json, here) {
    var next = json && json.next;
    if (next && next.kind === 'redirect') {
      return typeof next.payload === 'string' && /^https?:\/\//i.test(next.payload) ? next.payload : '';
    }
    try {
      var u = new URL(String((json && json.order_url) || ''), here);
      if (u.origin !== new URL(here).origin || (u.protocol !== 'http:' && u.protocol !== 'https:')) return '';
      u.searchParams.set('placed', '1');
      if (next && next.kind === 'html') u.searchParams.set('pay', '1');
      return u.href;
    } catch (e) { return ''; }
  }

  function fail(message, extra) {
    var e = { pointer: '', code: 'failed', message: message };
    for (var k in extra || {}) e[k] = extra[k];
    return { errors: [e] };
  }

  function refused(form, email, status, json) {
    var j = json || {};
    if (status !== 422) {
      var detail = typeof j.detail === 'string' && j.detail ? j.detail
        : Array.isArray(j.errors) && j.errors[0] && j.errors[0].message ? String(j.errors[0].message)
          : status === 429 ? word(form, 'slow') : word(form, 'failed');
      return fail(detail, { status: status });
    }
    var errors = (Array.isArray(j.errors) ? j.errors : []).map(function (e) {
      var out = { pointer: String((e && e.pointer) || ''), code: String((e && e.code) || ''), message: String((e && e.message) || '') };
      if (out.pointer === '/email' || out.pointer === '/contact/email') {
        showEmailError(form, out.message || word(form, 'email-bad'));
        out.shown = true;
      } else if (out.pointer === '/gateway' && out.code === 'too_many_open') {
        banks = banks.filter(function (b) { return b.form !== form; });
        banks.push({ form: form, email: email.toLowerCase(), message: out.message });
        paintBank(form);
      }
      return out;
    });
    return errors.length ? { errors: errors, status: status } : fail(word(form, 'failed'), { status: status });
  }

  function quote(form, q) {
    if (!part(form)) return { blocked: false };
    bind(form);
    var need = q && q.needs_account && typeof q.needs_account.message === 'string' ? q.needs_account.message : '';
    var notice = form.querySelector('[data-guest-account]');
    var text = form.querySelector('[data-guest-account-text]');
    var captcha = form.querySelector('[data-guest-captcha]');
    var help = form.querySelector('[data-guest-email-help]');
    if (help) help.hidden = !!need;
    if (notice) notice.hidden = !need;
    if (text && text.textContent !== need) text.textContent = need;
    if (captcha) captcha.hidden = !!need;
    paintBank(form);
    return { blocked: !!need };
  }

  function place(form, payload) {
    bind(form);
    var email = emailValue(form);
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      var bad = word(form, 'email-bad');
      showEmailError(form, bad);
      return Promise.resolve({ errors: [{ pointer: '/email', code: 'invalid', message: bad, shown: true }] });
    }
    if (!captchaAnswered(form)) {
      return Promise.resolve({ errors: [{ pointer: '/captcha', code: 'required', message: word(form, 'captcha') }] });
    }
    var held = bankFor(form);
    if (held && held.email === email.toLowerCase() && payload && payload.gateway === 'offline') {
      paintBank(form);
      return Promise.resolve({ errors: [{ pointer: '/gateway', code: 'too_many_open', message: held.message }] });
    }
    var order = guestOrder(payload);
    var data = new FormData();
    data.append('email', email);
    data.append('order', JSON.stringify(order));
    data.append('request_id', requestId(JSON.stringify([email.toLowerCase(), order])));
    var inputs = form.querySelectorAll('input, textarea');
    for (var i = 0; i < inputs.length; i++) {
      if (KEEP.indexOf(inputs[i].name) > -1 && typeof inputs[i].value === 'string') data.append(inputs[i].name, inputs[i].value);
    }
    return fetch(word(form, 'url'), { method: 'POST', headers: { Accept: 'application/json' }, credentials: 'same-origin', body: data })
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) { return { status: r.status, json: j }; });
      })
      .then(function (res) {
        if (res.status === 201) {
          forgetRequestId();
          var go = target(res.json, window.location.href);
          return go ? { go: go, order: (res.json && res.json.order) || null } : fail(word(form, 'failed'));
        }
        resetCaptcha();
        return refused(form, email, res.status, res.json);
      }, function () {
        resetCaptcha();
        return fail(window.navigator && window.navigator.onLine === false ? word(form, 'offline') : word(form, 'failed'));
      });
  }

  window.oscGuestCheckout = { quote: quote, place: place };
})();

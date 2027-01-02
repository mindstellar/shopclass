/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Role request notes: counts characters, and on the sign-up form shows only the note box and
// "start right away" line of the picked role. Without this script every box shows and posts.
(function () {
  'use strict';

  function count(area) {
    var out = document.getElementById(area.getAttribute('data-count'));
    if (out) {
      out.textContent = Array.from(area.value).length + ' / ' + (out.getAttribute('data-max') || area.maxLength);
    }
  }

  function sync(form) {
    var picked = form.querySelector('input[name="signup_role"]:checked');
    var value = picked ? picked.value : '';
    form.querySelectorAll('[data-role-note], [data-role-ok]').forEach(function (box) {
      box.hidden = (box.getAttribute('data-role-note') || box.getAttribute('data-role-ok')) !== value;
      box.querySelectorAll('textarea').forEach(function (area) {
        area.disabled = box.hidden;
      });
    });
  }

  document.addEventListener('input', function (event) {
    if (event.target.matches && event.target.matches('textarea[data-count]')) {
      count(event.target);
    }
  });

  document.addEventListener('change', function (event) {
    if (event.target.matches && event.target.matches('input[name="signup_role"]') && event.target.form) {
      sync(event.target.form);
    }
  });

  function start() {
    document.querySelectorAll('textarea[data-count]').forEach(count);
    document.querySelectorAll('input[name="signup_role"]').forEach(function (radio) {
      if (radio.form && !radio.form.hasAttribute('data-role-synced')) {
        radio.form.setAttribute('data-role-synced', '');
        sync(radio.form);
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
}());

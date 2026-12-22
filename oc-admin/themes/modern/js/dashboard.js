/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Fills dashboard widgets that load after the page, and retries the ones that failed.
(function () {
  'use strict';

  function show(box, state) {
    box.dataset.dashState = state;
    box.querySelector('.dash-widget-loading').hidden = state !== 'later';
    box.querySelector('.dash-widget-error').hidden = state !== 'error';
  }

  function load(box) {
    show(box, 'later');
    fetch(box.dataset.dashUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok || !data || !data.ok) {
            throw new Error('widget');
          }
          return data;
        });
      })
      .then(function (data) {
        box.innerHTML = data.html;
        delete box.dataset.dashState;
        // The chart's box arrived after the page: draw it, unless Google's loader still will.
        if (box.dataset.dashWidget === 'activity' && window.google && window.google.visualization) {
          window.drawChartListing();
        }
      })
      .catch(function () {
        show(box, 'error');
      });
  }

  document.querySelectorAll('[data-dash-widget]').forEach(function (box) {
    var retry = box.querySelector('[data-dash-retry]');
    if (retry) {
      retry.addEventListener('click', function () {
        load(box);
      });
    }
    if (box.dataset.dashState === 'later') {
      load(box);
    }
  });
}());

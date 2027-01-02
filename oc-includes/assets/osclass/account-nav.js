/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Closes the account menu while its toggle shows (a narrow screen) and opens it while the toggle is hidden.
(function () {
  'use strict';

  function fold() {
    document.querySelectorAll('details.oe-account-nav-menu').forEach(function (menu) {
      const toggle = menu.querySelector('.oe-account-nav-toggle');
      const narrow = !!toggle && getComputedStyle(toggle).display !== 'none';
      if (menu.oeNarrow !== narrow) {
        menu.oeNarrow = narrow;
        menu.open = !narrow;
      }
    });
  }

  fold();
  window.addEventListener('resize', fold);
}());

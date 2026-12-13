/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

(function () {
  'use strict';

  function init(layout) {
    const menu = layout.querySelector('.oe-account-nav-menu');
    const current = menu && menu.querySelector('[aria-current="page"]');
    if (current && menu.scrollWidth > menu.clientWidth) {
      const tab = current.getBoundingClientRect();
      const strip = menu.getBoundingClientRect();
      if (tab.left < strip.left || tab.right > strip.right) {
        menu.scrollLeft += (tab.left + tab.right - strip.left - strip.right) / 2;
      }
    }

    const button = layout.querySelector('.oe-account-toggle');
    const sidebar = layout.querySelector('.oe-account-aside');
    if (!button || !sidebar) return;

    const narrow = window.matchMedia('(max-width: 60rem)');
    let collapsed = false;

    function update() {
      const drawer = narrow.matches && layout.dataset.mobile === 'drawer';
      const desktopToggle = !narrow.matches && layout.dataset.navigation === 'sidebar' && layout.dataset.collapse === '1';
      const popover = drawer && 'popover' in sidebar && 'popoverTargetElement' in button;
      const hidden = desktopToggle && collapsed;
      button.toggleAttribute('data-enabled', drawer || desktopToggle);
      sidebar.hidden = hidden || (drawer && !popover);
      if (popover) {
        sidebar.popover = 'auto';
        const close = sidebar.querySelector('.oe-account-close');
        if (close) close.autofocus = true;
        button.popoverTargetElement = sidebar;
      } else {
        sidebar.removeAttribute('popover');
        button.removeAttribute('popovertarget');
      }
      button.setAttribute('aria-expanded', String(!hidden && !drawer));
    }

    function toggle() {
      if (sidebar.hasAttribute('popover')) return;
      sidebar.hidden = !sidebar.hidden;
      if (!narrow.matches) collapsed = sidebar.hidden;
      button.setAttribute('aria-expanded', String(!sidebar.hidden));
    }

    sidebar.addEventListener('beforetoggle', function (event) {
      if (event.target !== sidebar) return;
      button.setAttribute('aria-expanded', String(event.newState === 'open'));
    });
    sidebar.addEventListener('focusout', function (event) {
      if (event.relatedTarget && sidebar.hasAttribute('popover') && sidebar.matches(':popover-open')
        && !sidebar.contains(event.relatedTarget)) {
        sidebar.hidePopover();
      }
    });
    sidebar.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' || event.defaultPrevented || sidebar.hasAttribute('popover')) return;
      if (button.hasAttribute('data-enabled')) {
        toggle();
        button.focus();
      }
    });
    button.addEventListener('click', toggle);
    narrow.addEventListener('change', update);
    update();
  }

  function start() {
    document.querySelectorAll('.oe-account-layout').forEach(init);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
}());

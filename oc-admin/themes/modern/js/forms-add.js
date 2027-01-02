/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The Add field popover of the Forms screen: a name, the field types and, inside a form, the fields to reuse.
 * Used by forms-list.js and forms-fields.js through window.oscForms.addPopover().
 */
/* global osc */
(function () {
    'use strict';

    var forms = window.oscForms;
    var t = forms.config.strings;

    /*
     * The popover opens under (or over) a [data-fb-add] button, inside the .fb-add around it (wrap in the options).
     * created(reply, wrap) runs once the field exists; label(wrap) names the popover. A page whose popover has a
     * reuse list also gives offered(wrap) (the fields to list), where(id) and reused(id, wrap).
     * The page passes its clicks to click(target), which says whether the popover took it.
     */
    forms.addPopover = function (opts) {
        var announceTimer = 0;
        var made = 0;

        function popButton(pop) {
            return pop.parentNode.querySelector('[data-fb-add]');
        }

        function closePops(except) {
            document.querySelectorAll('.fb-pop:not([hidden])').forEach(function (pop) {
                if (pop.parentNode !== except) {
                    pop.hidden = true;
                    popButton(pop).setAttribute('aria-expanded', 'false');
                }
            });
        }

        function popBusy(pop, busy) {
            pop.querySelectorAll('button, input').forEach(function (el) { el.disabled = busy; });
        }

        function popError(pop, message) {
            var error = pop.querySelector('.fb-pop-error');
            error.textContent = message || '';
            error.hidden = !message;
        }

        function reuseItem(f) {
            return osc.el('li', {}, [osc.el('button', { type: 'button', 'class': 'fb-reuse-item', 'data-fb-reuse': String(f.id) }, [
                osc.el('b', { text: f.name }), osc.el('small', { text: opts.where(f.id) }), osc.el('span', { 'class': 'fb-type', text: f.type })
            ])]);
        }

        // The title follows the typed name, and the reuse list shows the offered fields that match it.
        function refreshPop(pop) {
            var name = pop.querySelector('input').value.trim();
            pop.querySelector('.fb-pop-title').textContent = name === '' ? t.createNew : t.createAs.replace('%s', name);
            var reuse = pop.querySelector('.fb-reuse');
            if (!reuse) {
                return;
            }
            var needle = name.toLowerCase();
            var offered = opts.offered(pop.parentNode);
            var shown = offered.filter(function (f) { return f.name.toLowerCase().indexOf(needle) !== -1; });
            reuse.replaceChildren(...shown.map(reuseItem));
            var none = pop.querySelector('.fb-pop-none');
            none.textContent = offered.length === 0 ? t.allAdded : t.noMatch;
            none.hidden = shown.length > 0;
            clearTimeout(announceTimer);
            announceTimer = setTimeout(function () {
                forms.announce(String(osc.plural(t.fieldsMatch, shown.length)).replace('%d', shown.length));
            }, 400);
        }

        // Opens on the side of the button with room, and scrolls inside when neither side fits it whole.
        function placePop(pop) {
            var gap = 12;
            var button = popButton(pop).getBoundingClientRect();
            var bar = document.getElementById('header');
            var above = button.top - (bar ? bar.getBoundingClientRect().bottom : 0) - gap;
            var below = window.innerHeight - button.bottom - gap;
            pop.style.maxBlockSize = '';
            var up = pop.offsetHeight > below && above > below;
            pop.classList.toggle('is-up', up);
            pop.style.maxBlockSize = Math.max(up ? above : below, 240) + 'px';
        }

        function openPop(wrap) {
            var pop = wrap.querySelector('.fb-pop');
            if (!pop) {
                pop = document.getElementById('fb-tpl-pop').content.firstElementChild.cloneNode(true);
                pop.id = 'fb-pop-' + (++made);
                var reuse = pop.querySelector('.fb-reuse');
                if (reuse) {
                    reuse.after(forms.quiet('', { 'class': 'fb-quiet fb-pop-none' }));
                }
                wrap.appendChild(pop);
                popButton(pop).setAttribute('aria-controls', pop.id);
            }
            if (opts.label) {
                pop.setAttribute('aria-label', opts.label(wrap));
            }
            pop.querySelector('input').value = '';
            popError(pop, '');
            closePops(wrap);
            refreshPop(pop);
            pop.hidden = false;
            placePop(pop);
            popButton(pop).setAttribute('aria-expanded', 'true');
            pop.querySelector('input').focus();
        }

        // Creates the field. A refused name stays in the popover with the message.
        function createField(pop, type) {
            var input = pop.querySelector('input');
            var name = input.value.trim();
            if (name === '') {
                popError(pop, t.typeNameFirst);
                input.focus();
                return;
            }
            popError(pop, '');
            popBusy(pop, true);
            forms.post('add_field', { s_name: name, field_type: type }).then(function (ret) {
                popBusy(pop, false);
                if (ret.error) {
                    popError(pop, ret.msg || t.ajaxError);
                    input.focus();
                    return;
                }
                closePops();
                opts.created(ret, pop.parentNode);
            });
        }

        // Controls in tab and arrow order: the name box, the type buttons, then the reuse items.
        function popControls(pop) {
            return Array.prototype.slice.call(pop.querySelectorAll('input, .fb-type-btn, .fb-reuse-item'));
        }

        // Where an arrow key goes from control `at`: 0 is the name box, 1..types the grid, the rest the reuse list.
        function arrowTarget(controls, at, types, key) {
            var last = controls.length - 1;
            var columns = 1;
            if (types > 0) {
                var top = controls[1].getBoundingClientRect().top;
                columns = controls.slice(1, types + 1).filter(function (c) { return c.getBoundingClientRect().top === top; }).length;
            }
            var inGrid = at >= 1 && at <= types;
            var below = last > types ? types + 1 : at;
            var down = at === 0 ? 1 : inGrid ? (at + columns <= types ? at + columns : below) : at + 1;
            var up = at === 0 ? 0 : inGrid ? (at - columns >= 1 ? at - columns : 0) : (at - 1 > types ? at - 1 : types || 0);
            var next = { ArrowDown: down, ArrowUp: up, ArrowRight: inGrid && at < types ? at + 1 : at, ArrowLeft: inGrid && at > 1 ? at - 1 : at }[key];
            return Math.min(next, last);
        }

        // Arrows move through the type grid and the reuse list, Left and Right inside the name; Tab stays inside; Escape closes.
        document.addEventListener('keydown', function (e) {
            var pop = e.target.closest ? e.target.closest('.fb-pop') : null;
            if (!pop) {
                return;
            }
            var controls = popControls(pop);
            var at = controls.indexOf(e.target);
            if (e.key === 'Escape') {
                e.preventDefault();
                var button = popButton(pop);
                closePops();
                button.focus();
            } else if (e.key === 'Tab' && e.shiftKey === (at === 0) && (at === 0 || at === controls.length - 1)) {
                e.preventDefault();
                controls[at === 0 ? controls.length - 1 : 0].focus();
            } else if (at === 0 ? /^Arrow(Up|Down)$/.test(e.key) : at > 0 && e.key.indexOf('Arrow') === 0) {
                e.preventDefault();
                controls[arrowTarget(controls, at, pop.querySelectorAll('.fb-type-btn').length, e.key)].focus();
            }
        });

        document.addEventListener('input', function (e) {
            var pop = e.target.closest ? e.target.closest('.fb-pop') : null;
            if (pop) {
                popError(pop, '');
                refreshPop(pop);
            }
        });

        function click(target) {
            var addButton = target.closest('[data-fb-add]');
            if (addButton) {
                if (addButton.getAttribute('aria-expanded') === 'true') {
                    closePops();
                } else {
                    openPop(addButton.closest('.fb-add'));
                }
                return true;
            }
            var pop = target.closest('.fb-pop');
            if (!pop) {
                closePops();
                return false;
            }
            var typeButton = target.closest('.fb-type-btn');
            var reuse = target.closest('.fb-reuse-item');
            if (typeButton) {
                createField(pop, typeButton.getAttribute('data-fb-type'));
            } else if (reuse) {
                closePops();
                opts.reused(reuse.getAttribute('data-fb-reuse'), pop.parentNode);
                popButton(pop).focus();
            }
            return true;
        }

        return { click: click };
    };
}());

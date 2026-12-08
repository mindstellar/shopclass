/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Forms > Manage forms: the list. Reorder (drag and keys), collapse, the current form, search, the Add field popover,
 * New form, the category tree and the delete dialogs. Opening and saving the editors is forms.js (window.oscForms).
 */
/* global osc, setJsMessage */
(function () {
    'use strict';

    var forms = window.oscForms;
    var list = document.getElementById('forms-list');
    if (!forms || !list) {
        return;
    }

    var config = forms.config;
    var t = config.strings;
    var COLLAPSE_KEY = 'cf_collapsed_forms';
    var timers = {};

    function cards() {
        return Array.prototype.slice.call(list.querySelectorAll('.fb-card'));
    }

    function rowsOf(ul) {
        return Array.prototype.slice.call(ul.querySelectorAll(':scope > .fb-row'));
    }

    // ---- Which form is current ---------------------------------------------------

    function navItemsOf(card) {
        return forms.navItems(forms.cardKey(card));
    }

    function cardForNav(item) {
        var key = item.hash.replace(/^#fb-/, '');
        return cards().filter(function (c) { return forms.cardKey(c) === key; })[0] || null;
    }

    // ---- Counts and empty lines --------------------------------------------------

    function setCount(badge, total) {
        if (badge) {
            badge.textContent = String(total);
            badge.classList.toggle('is-zero', total === 0);
        }
    }

    function refreshCard(card) {
        var total = card.querySelectorAll('.fb-rows > .fb-row').length;
        setCount(card.querySelector('.fb-card-title .osc-count'), total);
        navItemsOf(card).forEach(function (item) { setCount(item.querySelector('.osc-count'), total); });
        var quiet = card.querySelector('.fb-card-foot > .fb-quiet');
        if (total > 0 && quiet) {
            quiet.remove();
        } else if (total === 0 && !quiet) {
            card.querySelector('.fb-card-foot').append(forms.quiet(card.getAttribute('data-fb-empty') || t.noFields));
        }
        forms.refreshSummary();
    }

    // The Forms tab counts the forms on the screen.
    function refreshTabCount() {
        setCount(document.querySelector('.osc-tabnav [aria-current="page"] .osc-count'), cards().length);
    }

    // ---- Saving an order ---------------------------------------------------------

    // Sends a card's save and says how it went. The preview shows saved data, so it reloads after the save.
    function sendSave(card, action, body) {
        return forms.send(action, body).then(function (ret) {
            forms.note(card, ret ? t.saved : '');
            if (ret) {
                forms.announce(t.saved);
                forms.refreshPreview();
            }
            return ret;
        });
    }

    // One request per key, a moment after the last change.
    function saveSoon(key, card, action, body) {
        forms.note(card, t.saving);
        clearTimeout(timers[key]);
        timers[key] = setTimeout(function () { sendSave(card, action, body); }, 250);
        refreshCard(card);
    }

    function formBody(ul) {
        var ids = rowsOf(ul).map(function (row) { return row.getAttribute('data-field-id'); });
        return { form_id: ul.getAttribute('data-fb-form'), fields: JSON.stringify(ids) };
    }

    function saveForm(ul) {
        saveSoon('form-' + ul.getAttribute('data-fb-form'), ul.closest('.fb-card'), 'form_set_fields', formBody(ul));
    }

    // A built-in form's order is read across all of its groups.
    function saveSlot(card) {
        var slot = card.getAttribute('data-fb-slot');
        var names = Array.prototype.map.call(card.querySelectorAll('.fb-rows > .fb-row'), function (row) { return row.getAttribute('data-builtin'); });
        saveSoon('slot-' + slot, card, 'form_slot_order', { slot: slot, order: JSON.stringify(names) });
    }

    function saveList(ul) {
        if (ul.getAttribute('data-fb-slot')) {
            saveSlot(ul.closest('.fb-card'));
        } else {
            saveForm(ul);
        }
    }

    function makeSortable(ul) {
        osc.sortable(ul, {
            group: ul.getAttribute('data-fb-slot') ? { name: 'slot', pull: false, put: false } : undefined,
            handle: '.fb-grip',
            onUpdate: function () { saveList(ul); }
        });
    }

    // Arrow keys, Home and End on a row's grip do what dragging does.
    document.addEventListener('keydown', function (e) {
        var grip = e.target.closest ? e.target.closest('.fb-grip') : null;
        if (!grip) {
            return;
        }
        var row = grip.closest('.fb-row');
        var ul = row.closest('.fb-rows');
        var rows = rowsOf(ul);
        var at = rows.indexOf(row);
        var to = e.key === 'ArrowUp' ? at - 1 : e.key === 'ArrowDown' ? at + 1 : e.key === 'Home' ? 0 : e.key === 'End' ? rows.length - 1 : -2;
        if (to === -2) {
            return;
        }
        e.preventDefault();
        if (to < 0 || to >= rows.length || to === at) {
            return;
        }
        if (to < at) {
            ul.insertBefore(row, rows[to]);
        } else {
            ul.insertBefore(row, rows[to].nextSibling);
        }
        grip.focus();
        forms.announce(t.moved.replace('%1$d', to + 1).replace('%2$d', rows.length));
        saveList(ul);
    });

    // ---- Collapse ----------------------------------------------------------------

    function collapsedSet() {
        try {
            var raw = localStorage.getItem(COLLAPSE_KEY);
            if (raw !== null) {
                return new Set(JSON.parse(raw));
            }
        } catch (e) { void e; }
        // First visit: only the first custom form stays open.
        var custom = cards().filter(function (c) { return c.hasAttribute('data-fb-form'); });
        return new Set(custom.slice(1).map(function (c) { return c.getAttribute('data-fb-form'); }));
    }

    function collapseId(card) {
        return card.getAttribute('data-fb-form') || forms.cardKey(card);
    }

    // A card holding the open row stays open.
    function applyCollapsed() {
        var set = collapsedSet();
        cards().forEach(function (card) {
            forms.setCollapsed(card, set.has(collapseId(card)) && !card.querySelector('.fb-row.is-selected'));
        });
    }

    function toggleCollapse(card) {
        var collapsed = !card.classList.contains('is-collapsed');
        forms.setCollapsed(card, collapsed);
        var set = new Set(cards().filter(function (c) { return c.classList.contains('is-collapsed'); }).map(collapseId));
        try { localStorage.setItem(COLLAPSE_KEY, JSON.stringify(Array.from(set))); } catch (e) { void e; }
    }

    // ---- Search ------------------------------------------------------------------

    // While searching, every card with a match shows open; clearing the search brings the stored state back.
    function filter(query) {
        var needle = query.trim().toLowerCase();
        var any = false;
        list.classList.toggle('is-searching', needle !== '');
        function has(text) { return needle === '' || String(text).toLowerCase().indexOf(needle) !== -1; }
        cards().forEach(function (card) {
            var titleEl = card.querySelector('.fb-card-title');
            var formMatch = has(titleEl ? titleEl.firstChild && titleEl.firstChild.textContent : '');
            var shown = formMatch;
            card.querySelectorAll('.fb-row').forEach(function (row) {
                var nameEl = row.querySelector('.fb-name b');
                var match = formMatch || has(nameEl ? nameEl.textContent : '');
                row.hidden = !match;
                shown = shown || match;
            });
            card.hidden = !shown;
            any = any || shown;
            if (needle !== '') {
                forms.setCollapsed(card, false);
            }
            navItemsOf(card).forEach(function (item) { item.closest('li').hidden = !shown; });
        });
        if (needle === '') {
            applyCollapsed();
        }
        var none = list.querySelector('[data-fb-nomatch]');
        if (!any && !none) {
            list.appendChild(forms.quiet(t.noMatch, { 'data-fb-nomatch': '' }));
        } else if (any && none) {
            none.remove();
        }
    }

    // ---- The Add field popover ---------------------------------------------------

    var popTemplate = document.getElementById('fb-tpl-pop');
    var announceTimer = 0;

    function popOf(wrap) {
        return wrap.querySelector('.fb-pop');
    }

    function popButton(pop) {
        return pop.parentNode.querySelector('[data-fb-add]');
    }

    function closePops(except) {
        list.querySelectorAll('.fb-pop:not([hidden])').forEach(function (pop) {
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

    function cardName(card) {
        return card.querySelector('.fb-card-title').firstChild.textContent.trim();
    }

    // "In <forms>" or "Not in any form", read from the cards on the screen so it follows every add and remove.
    function whereOf(id) {
        var names = cards().filter(function (card) { return card.querySelector('.fb-rows > .fb-row[data-field-id="' + id + '"]'); }).map(cardName);
        return names.length ? t.inForms.replace('%s', names.join(', ')) : t.notInForm;
    }

    function reuseItem(f) {
        return osc.el('li', {}, [osc.el('button', { type: 'button', 'class': 'fb-reuse-item', 'data-fb-reuse': String(f.id) }, [
            osc.el('b', { text: f.name }), osc.el('small', { text: whereOf(f.id) }), osc.el('span', { 'class': 'fb-type', text: f.type })
        ])]);
    }

    // Fills the popover for its card: the title follows the typed name, the reuse list leaves out fields already in the form.
    function refreshPop(pop) {
        var card = pop.closest('.fb-card');
        var name = pop.querySelector('input').value.trim();
        var needle = name.toLowerCase();
        var present = {};
        rowsOf(card.querySelector('.fb-rows')).forEach(function (row) { present[row.getAttribute('data-field-id')] = true; });
        var offered = config.fields.filter(function (f) { return !present[String(f.id)]; });
        var shown = offered.filter(function (f) { return f.name.toLowerCase().indexOf(needle) !== -1; });
        pop.querySelector('.fb-pop-title').textContent = name === '' ? t.createNew : t.createAs.replace('%s', name);
        pop.querySelector('.fb-reuse').replaceChildren(...shown.map(reuseItem));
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
        var card = wrap.closest('.fb-card');
        var pop = popOf(wrap);
        if (!pop) {
            pop = popTemplate.content.firstElementChild.cloneNode(true);
            pop.id = 'fb-pop-' + forms.cardKey(card);
            pop.querySelector('.fb-reuse').after(forms.quiet('', { 'class': 'fb-quiet fb-pop-none' }));
            wrap.appendChild(pop);
            popButton(pop).setAttribute('aria-controls', pop.id);
        }
        pop.setAttribute('aria-label', t.addFieldTo.replace('%s', cardName(card)));
        pop.querySelector('input').value = '';
        popError(pop, '');
        closePops(wrap);
        refreshPop(pop);
        pop.hidden = false;
        placePop(pop);
        popButton(pop).setAttribute('aria-expanded', 'true');
        pop.querySelector('input').focus();
    }

    // Controls in tab and arrow order: the search box, the type buttons, then the reuse items.
    function popControls(pop) {
        return Array.prototype.slice.call(pop.querySelectorAll('input, .fb-type-btn, .fb-reuse-item'));
    }

    function reuseField(card, id) {
        var field = config.fields.filter(function (f) { return String(f.id) === String(id); })[0];
        if (field) {
            card.querySelector('.fb-rows').appendChild(forms.fromHtml(field.row));
            saveForm(card.querySelector('.fb-rows'));
            forms.announce(field.name);
        }
    }

    // Creates the field, saves the form with it at once and opens it in the editor. A refused name stays in the
    // popover; if the form cannot be saved the row goes again, and the field waits under Not in any form.
    function createField(pop, type) {
        var input = pop.querySelector('input');
        var name = input.value.trim();
        if (name === '') {
            popError(pop, t.typeNameFirst);
            input.focus();
            return;
        }
        var card = pop.closest('.fb-card');
        var ul = card.querySelector('.fb-rows');
        popError(pop, '');
        popBusy(pop, true);
        forms.post('add_field', { s_name: name, field_type: type }).then(function (ret) {
            popBusy(pop, false);
            if (ret.error) {
                popError(pop, ret.msg || t.ajaxError);
                input.focus();
                return;
            }
            var row = newFieldRow(ret);
            closePops();
            ul.appendChild(row);
            clearTimeout(timers['form-' + ul.getAttribute('data-fb-form')]);
            forms.note(card, t.saving);
            refreshCard(card);
            sendSave(card, 'form_set_fields', formBody(ul)).then(function (saved) {
                if (saved) {
                    row.querySelector('.fb-open').click();
                } else {
                    row.remove();
                    refreshCard(card);
                }
            });
        });
    }

    // Where an arrow key goes from control `at`: 0 is the search box, 1..types the grid, the rest the reuse list.
    function arrowTarget(controls, at, types, key) {
        var last = controls.length - 1;
        var columns = 1;
        if (types > 0) {
            var top = controls[1].getBoundingClientRect().top;
            columns = controls.slice(1, types + 1).filter(function (c) { return c.getBoundingClientRect().top === top; }).length;
        }
        var inGrid = at >= 1 && at <= types;
        var down = at === 0 ? 1 : inGrid ? (at + columns <= types ? at + columns : types + 1) : at + 1;
        var up = at === 0 ? 0 : inGrid ? (at - columns >= 1 ? at - columns : 0) : (at - 1 > types ? at - 1 : types || 0);
        var next = { ArrowDown: down, ArrowUp: up, ArrowRight: inGrid && at < types ? at + 1 : at, ArrowLeft: inGrid && at > 1 ? at - 1 : at }[key];
        return Math.min(next, last);
    }

    // Arrows move through the type grid and the reuse list; Tab stays inside; Escape closes.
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
        } else if (e.key.indexOf('Arrow') === 0 && at !== -1) {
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

    // The row for a field just created, from the page's row template.
    function newFieldRow(ret) {
        var row = forms.fromTemplate('fb-tpl-row', { id: ret.field_id, name: ret.field_name, type: ret.type_label || '' });
        config.fields.push({ id: ret.field_id, name: ret.field_name, type: ret.type_label || '', row: row.outerHTML });
        return row;
    }

    // ---- Category tree (New form dialog and the form editor) ----------------------

    function setFold(li, open) {
        li.classList.toggle('is-open', open);
        li.querySelector(':scope > .fb-tree-row .fb-tree-fold').setAttribute('aria-expanded', String(open));
    }

    // The count line, each parent's "n" or "n · k selected", and a dash on a parent with only some below it ticked.
    function syncTree(tree) {
        tree.querySelector('[data-fb-tree-count]').textContent = t.treeCount
            .replace('%1$d', tree.querySelectorAll('input:checked').length).replace('%2$d', tree.querySelectorAll('input[type="checkbox"]').length);
        tree.querySelectorAll('li').forEach(function (li) {
            var below = li.querySelector(':scope > ul');
            if (!below) {
                return;
            }
            var box = li.querySelector(':scope > .fb-tree-row input');
            var on = below.querySelectorAll('input:checked').length;
            box.indeterminate = !box.checked && on > 0;
            li.querySelector(':scope > .fb-tree-row .fb-tree-n').textContent = on
                ? t.treeSome.replace('%1$d', below.querySelectorAll('input').length).replace('%2$d', on)
                : String(below.querySelectorAll('input').length);
        });
    }

    // Branches with a ticked category start open.
    function initTree(tree) {
        syncTree(tree);
        tree.querySelectorAll('li').forEach(function (li) {
            if (li.querySelector(':scope > ul input:checked')) {
                setFold(li, true);
            }
        });
    }

    // Shows the categories whose name has the text, and the branches that lead to them; a match shows what is below it.
    function filterLevel(ul, needle, inherited) {
        var any = false;
        Array.prototype.forEach.call(ul.children, function (li) {
            var own = inherited || li.querySelector(':scope > .fb-tree-row .fb-check span').textContent.toLowerCase().indexOf(needle) !== -1;
            var sub = li.querySelector(':scope > ul');
            var below = sub ? filterLevel(sub, needle, own) : false;
            li.hidden = !(own || below);
            any = any || !li.hidden;
        });
        return any;
    }

    function findCategory(tree, query) {
        var needle = query.trim().toLowerCase();
        var ul = tree.querySelector(':scope > ul');
        var any = ul ? filterLevel(ul, needle, false) : true;
        var none = tree.querySelector('.fb-tree-none');
        tree.classList.toggle('is-finding', needle !== '');
        if (!any && !none) {
            tree.appendChild(forms.quiet(t.noMatch, { 'class': 'fb-quiet fb-tree-none' }));
        } else if (any && none) {
            none.remove();
        }
    }

    // Ticking a parent ticks everything below it; a parent is ticked while everything below it is.
    document.addEventListener('change', function (e) {
        var tree = e.target.closest ? e.target.closest('.fb-tree') : null;
        if (!tree || e.target.type !== 'checkbox') {
            return;
        }
        var li = e.target.closest('li');
        li.querySelectorAll(':scope > ul input').forEach(function (box) { box.checked = e.target.checked; });
        for (var up = li.parentElement.closest('li'); up; up = up.parentElement.closest('li')) {
            var below = up.querySelectorAll(':scope > ul input');
            up.querySelector(':scope > .fb-tree-row input').checked = up.querySelectorAll(':scope > ul input:checked').length === below.length;
        }
        syncTree(tree);
    });

    document.addEventListener('input', function (e) {
        var find = e.target.closest ? e.target.closest('.fb-tree-top input') : null;
        if (find) {
            findCategory(find.closest('.fb-tree'), find.value);
        }
    });

    // Enter in the Find box must not send the form around it.
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.closest && e.target.closest('.fb-tree-top input')) {
            e.preventDefault();
        }
    });

    // A form editor's tree is drawn after the page loads.
    var paneEl = document.getElementById('fb-pane');
    if (paneEl) {
        paneEl.addEventListener('fb-editor-shown', function () { paneEl.querySelectorAll('.fb-tree').forEach(initTree); });
    }

    // ---- New form dialog -------------------------------------------

    var addDialog = document.getElementById('addDialog');
    var addForm = document.getElementById('addDialogForm');
    var addName = document.getElementById('addDialogName');
    var addError = document.getElementById('addDialogError');
    var addTree = addForm ? addForm.querySelector('.fb-tree') : null;

    function openAdd() {
        addDialog.querySelector('.osc-dialog-title-text').textContent = t.newForm;
        addForm.reset();
        addError.hidden = true;
        if (addTree) {
            addTree.querySelectorAll('li.is-open').forEach(function (li) { setFold(li, false); });
            findCategory(addTree, '');
            syncTree(addTree);
        }
        addDialog.showModal();
        addName.focus();
    }

    function addFail(message) {
        addError.textContent = message || t.ajaxError;
        addError.hidden = false;
        addName.focus();
    }

    // A new form's card and navigator item, from the page's templates.
    function newFormCard(id, name) {
        var card = forms.fromTemplate('fb-tpl-card', { id: id, name: name });
        var empty = list.querySelector(':scope > .fb-quiet');
        if (empty) {
            empty.remove();
        }
        list.appendChild(card);
        makeSortable(card.querySelector('.fb-rows'));
        config.forms[id] = name;
        var nav = document.querySelector('.fb-nav > ul');
        if (nav) {
            nav.appendChild(forms.fromTemplate('fb-tpl-nav', { id: id, name: name }));
        }
        refreshTabCount();
        return card;
    }

    if (addForm) {
        addForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var name = addName.value.trim();
            if (name === '') {
                addFail(t.nameNeeded);
                return;
            }
            var submit = addForm.querySelector('[type="submit"]');
            submit.disabled = true;
            var data = new FormData(addForm);
            data.set('group_name', name);
            var names = Array.prototype.map.call(addForm.querySelectorAll('input[name="categories[]"]:checked'), function (box) {
                return config.catNames[box.value];
            }).filter(Boolean);
            forms.post('add_group', data).then(function (ret) {
                submit.disabled = false;
                if (ret.error) {
                    addFail(ret.msg);
                    return;
                }
                addDialog.close();
                var card = newFormCard(ret.group_id, ret.group_name);
                forms.showCategories(ret.group_id, names);
                forms.switchTo(card);
                card.querySelector('[data-fb-add]').focus();
            });
        });
    }

    // ---- Delete and remove -------------------------------------------------------

    function askDelete(modalId, attr, id) {
        var modal = document.getElementById(modalId);
        modal.setAttribute(attr, id);
        modal.showModal();
    }

    function removeField(id) {
        list.querySelectorAll('.fb-row[data-field-id="' + id + '"]').forEach(function (row) {
            var card = row.closest('.fb-card');
            row.remove();
            refreshCard(card);
        });
        config.fields = config.fields.filter(function (f) { return String(f.id) !== String(id); });
    }

    function removeForm(id) {
        var card = list.querySelector('.fb-card[data-fb-form="' + id + '"]');
        var wasCurrent = card && card.classList.contains('is-current');
        if (card) {
            navItemsOf(card).forEach(function (item) { item.closest('li').remove(); });
            card.remove();
        }
        delete config.forms[id];
        refreshTabCount();
        if (wasCurrent) {
            forms.setCurrent(cards()[0]);
        }
    }

    function confirmDelete(modalId, attr, action, done) {
        var modal = document.getElementById(modalId);
        var id = modal.getAttribute(attr);
        modal.close();
        forms.send(action, { id: id }).then(function (ret) {
            if (ret && ret.ok) {
                setJsMessage('ok', ret.ok);
                done(id);
                forms.close();
            }
        });
    }

    // ---- Clicks ------------------------------------------------------------------

    document.addEventListener('click', function (e) {
        var target = e.target.closest ? e.target : null;
        if (!target) {
            return;
        }
        var fold = target.closest('button.fb-tree-fold');
        if (fold) {
            var branch = fold.closest('li');
            setFold(branch, !branch.classList.contains('is-open'));
            return;
        }
        var toggle = target.closest('.fb-toggle');
        if (toggle) {
            var toggled = toggle.closest('.fb-card');
            var expanding = toggled.classList.contains('is-collapsed');
            toggleCollapse(toggled);
            if (expanding) {
                forms.switchTo(toggled);
            }
            return;
        }
        var navCard = target.closest('.fb-nav-item') ? cardForNav(target.closest('.fb-nav-item')) : null;
        if (navCard) {
            e.preventDefault();
            forms.switchTo(navCard);
            return;
        }
        // While the discard question for another form's editor is open, the click waits for the answer.
        var inCard = target.closest('.fb-card');
        if (inCard && !target.closest('.fb-open, [data-fb-edit]') && !forms.switchTo(inCard)) {
            return;
        }
        var addButton = target.closest('[data-fb-add]');
        if (addButton) {
            var wrap = addButton.closest('.fb-add');
            var pop = popOf(wrap);
            if (pop && !pop.hidden) {
                closePops();
            } else {
                openPop(wrap);
            }
            return;
        }
        var typeButton = target.closest('.fb-type-btn');
        if (typeButton) {
            createField(typeButton.closest('.fb-pop'), typeButton.getAttribute('data-fb-type'));
            return;
        }
        var reuse = target.closest('.fb-reuse-item');
        if (reuse) {
            var reusePop = reuse.closest('.fb-pop');
            var reuseButton = popButton(reusePop);
            closePops();
            reuseField(reusePop.closest('.fb-card'), reuse.getAttribute('data-fb-reuse'));
            reuseButton.focus();
            return;
        }
        if (!target.closest('.fb-pop')) {
            closePops();
        }

        var newForm = target.closest('[data-fb-new="form"]');
        if (newForm) {
            e.preventDefault();
            openAdd();
            return;
        }
        var removeButton = target.closest('[data-fb-remove-field]');
        if (removeButton) {
            var formList = list.querySelector('.fb-rows[data-fb-form="' + removeButton.getAttribute('data-fb-form-id') + '"]');
            var row = formList && formList.querySelector(':scope > .fb-row[data-field-id="' + removeButton.getAttribute('data-fb-remove-field') + '"]');
            if (row) {
                row.remove();
                saveForm(formList);
                forms.close();
            }
            return;
        }
        var deleteField = target.closest('[data-fb-delete-field]');
        if (deleteField) {
            askDelete('deleteModal', 'data-field-id', deleteField.getAttribute('data-fb-delete-field'));
            return;
        }
        var deleteFormButton = target.closest('[data-fb-delete-form]');
        if (deleteFormButton) {
            askDelete('deleteGroupModal', 'data-group-id', deleteFormButton.getAttribute('data-fb-delete-form'));
            return;
        }
    });

    var deleteFieldSubmit = document.getElementById('deleteSubmit');
    if (deleteFieldSubmit) {
        deleteFieldSubmit.addEventListener('click', function () {
            confirmDelete('deleteModal', 'data-field-id', 'delete_field', removeField);
        });
    }
    var deleteFormSubmit = document.getElementById('deleteGroupSubmit');
    if (deleteFormSubmit) {
        deleteFormSubmit.addEventListener('click', function () {
            confirmDelete('deleteGroupModal', 'data-group-id', 'delete_group', removeForm);
        });
    }

    var search = document.getElementById('fb-search');
    if (search) {
        search.addEventListener('input', function () { filter(search.value); });
    }

    // Move fields that sit straight on categories (from before Forms) into forms, then reload.
    var migrate = document.getElementById('migrate-legacy-button');
    if (migrate) {
        migrate.addEventListener('click', function () {
            migrate.disabled = true;
            forms.send('migrate_loose_fields', {}).then(function (ret) {
                if (ret && ret.ok) {
                    setJsMessage('ok', ret.ok);
                    setTimeout(function () { window.location.reload(); }, 600);
                } else {
                    migrate.disabled = false;
                }
            });
        });
    }

    document.querySelectorAll('.fb-tree').forEach(initTree);
    list.querySelectorAll('.fb-rows').forEach(makeSortable);
    applyCollapsed();
})();

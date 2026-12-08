/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Forms > All fields: the search and Show filters, Add field (forms-add.js), opening a field in the side pane
 * (forms.js), and keeping the rows and counts in step with what was saved.
 */
/* global osc, setJsMessage */
(function () {
    'use strict';

    var forms = window.oscForms;
    var table = document.querySelector('.fb-table');
    var wrap = table.closest('.fb-table-wrap');
    var body = table.querySelector('tbody');
    var yes = wrap.dataset.fbYes;
    var search = document.getElementById('fb-fields-search');
    var show = document.getElementById('fb-fields-show');
    var empty = document.getElementById('fb-fields-empty');
    var none = document.getElementById('fb-fields-none');
    var pane = document.getElementById('fb-pane');

    function rows() {
        return Array.prototype.slice.call(body.querySelectorAll('tr[data-field-id]'));
    }

    function count(text, n) {
        return String(osc.plural(text, n)).replace('%d', n);
    }

    // Writes the numbers again in the tab, the navigator, the Show choices and, while no editor is open, the summary.
    // PHP prints each text once, in data-fb-text on the element that shows it.
    function refreshCounts() {
        var all = rows();
        var unplaced = all.filter(function (row) { return row.dataset.fbUsed === '0'; });
        var n = {
            total: all.length,
            placed: all.length - unplaced.length,
            unplaced: unplaced.length,
            filters: all.filter(function (row) { return row.dataset.fbFilter === '1'; }).length
        };
        document.querySelectorAll('.osc-tabnav [aria-current="page"] .osc-count, .fb-nav-more [aria-current] .osc-count').forEach(function (badge) {
            forms.setCount(badge, n.total);
        });
        document.querySelectorAll('[data-fb-count]').forEach(function (el) {
            el.textContent = count(JSON.parse(el.dataset.fbText), n[el.dataset.fbCount]);
        });
        var waiting = pane.querySelector('[data-fb-unplaced]');
        if (waiting) {
            waiting.hidden = n.unplaced === 0;
            pane.querySelector('[data-fb-all-placed]').hidden = n.unplaced > 0;
            waiting.querySelector('.fb-chips').replaceChildren(...unplaced.map(function (row) {
                return osc.el('li', { text: row.querySelector('.fb-table-open').textContent });
            }));
        }
    }

    function matches(row, text) {
        if (show.value === 'none' && row.dataset.fbUsed !== '0') {
            return false;
        }
        if (show.value === 'filter' && row.dataset.fbFilter !== '1') {
            return false;
        }

        return row.textContent.toLowerCase().indexOf(text) !== -1;
    }

    function filter() {
        var text = search.value.trim().toLowerCase();
        var shown = 0;
        var all = rows();
        all.forEach(function (row) {
            var ok = matches(row, text);
            row.hidden = !ok;
            shown += ok ? 1 : 0;
        });
        wrap.hidden = all.length === 0;
        none.hidden = all.length > 0;
        empty.hidden = shown > 0 || all.length === 0;
        if (text !== '') {
            forms.announce(count(forms.config.strings.fieldsMatch, shown));
        }
    }

    search.addEventListener('input', filter);
    show.addEventListener('change', filter);

    table.addEventListener('click', function (e) {
        var open = e.target.closest('.fb-table-open');
        if (open) {
            forms.open({ kind: 'field', id: open.closest('tr').dataset.fieldId, opener: open });
        }
    });

    // A saved field's name, type and Filter show in its row at once, from the save reply.
    document.addEventListener('fb:field-saved', function (e) {
        var saved = e.detail;
        var row = rows().filter(function (r) { return r.dataset.fieldId === saved.id; })[0];
        if (!row) {
            return;
        }
        row.dataset.fbFilter = saved.filter ? '1' : '0';
        row.querySelector('.fb-table-open').textContent = saved.name;
        row.querySelector('td.fb-type').textContent = saved.type;
        row.querySelector('td.fb-filter').textContent = saved.filter ? yes : '—';
        refreshCounts();
        filter();
    });
    pane.addEventListener('fb-summary-shown', refreshCounts);

    // A new field goes where a reload lists it: after the other unordered ones (position 0). A search or Show that would hide it is cleared.
    function addRow(reply) {
        var row = forms.fromTemplate('fb-tpl-field', { id: reply.field_id, name: reply.field_name, type: reply.type_label || '' }).querySelector('tbody tr');
        body.insertBefore(row, rows().filter(function (r) { return Number(r.dataset.fbPosition) > 0; })[0] || null);
        if (!matches(row, search.value.trim().toLowerCase())) {
            search.value = '';
            show.value = 'all';
        }
        refreshCounts();
        filter();
        return row;
    }

    var addPopover = forms.addPopover({
        created: function (reply) { addRow(reply).querySelector('.fb-table-open').click(); }
    });
    document.addEventListener('click', function (e) { addPopover.click(e.target); });

    // Deleting a field changes the counts on the page, so it reloads once the field is gone.
    var deleteModal = document.getElementById('deleteModal');
    document.addEventListener('click', function (e) {
        var del = e.target.closest('[data-fb-delete-field]');
        if (del) {
            deleteModal.setAttribute('data-field-id', del.getAttribute('data-fb-delete-field'));
            deleteModal.showModal();
        }
    });
    document.getElementById('deleteSubmit').addEventListener('click', function () {
        var id = deleteModal.getAttribute('data-field-id');
        deleteModal.close();
        forms.send('delete_field', { id: id }).then(function (reply) {
            if (reply && reply.ok) {
                setJsMessage('ok', reply.ok);
                setTimeout(function () { window.location.reload(); }, 600);
            }
        });
    });
}());

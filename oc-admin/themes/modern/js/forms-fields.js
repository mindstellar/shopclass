/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Forms > All fields: the search and Show filters, opening a field in the side pane (forms.js), and keeping
 * a row in step with a saved field.
 */
/* global osc, setJsMessage */
(function () {
    'use strict';

    var forms = window.oscForms;
    var table = document.querySelector('.fb-table');
    if (!forms || !table) {
        return;
    }

    var yes = table.closest('.fb-table-wrap').dataset.fbYes;
    var search = document.getElementById('fb-fields-search');
    var show = document.getElementById('fb-fields-show');
    var empty = document.getElementById('fb-fields-empty');
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[data-field-id]'));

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
        rows.forEach(function (row) {
            var ok = matches(row, text);
            row.hidden = !ok;
            shown += ok ? 1 : 0;
        });
        empty.hidden = shown > 0;
        if (text !== '') {
            forms.announce(String(osc.plural(forms.config.strings.fieldsMatch, shown)).replace('%d', shown));
        }
    }

    search.addEventListener('input', filter);
    show.addEventListener('change', filter);

    // The page head's search works here too: it fills this search, which also matches the form chips.
    var headSearch = document.getElementById('fb-search');
    if (headSearch) {
        headSearch.addEventListener('input', function () {
            search.value = headSearch.value;
            filter();
        });
    }

    table.addEventListener('click', function (e) {
        var open = e.target.closest('.fb-table-open');
        if (open) {
            forms.open({ kind: 'field', id: open.closest('tr').dataset.fieldId, opener: open });
        }
    });

    // A saved field's name, type and Filter show in its row at once, from the save reply.
    document.addEventListener('fb:field-saved', function (e) {
        var saved = e.detail;
        var row = rows.filter(function (r) { return r.dataset.fieldId === saved.id; })[0];
        if (!row) {
            return;
        }
        row.dataset.fbFilter = saved.filter ? '1' : '0';
        row.querySelector('.fb-table-open').textContent = saved.name;
        row.querySelector('td.fb-type').textContent = saved.type;
        row.querySelector('td.fb-filter').textContent = saved.filter ? yes : '—';
        filter();
    });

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

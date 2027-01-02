/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Forms > Manage forms: the side pane. A click on a row or a form's "…" button loads its editor into
 * #fb-pane; closing brings the summary back. The open editor is kept in the URL hash. The list
 * scripts use window.oscForms.
 */
/* global osc, setJsMessage */
(function () {
    'use strict';

    var pane = document.getElementById('fb-pane');
    var configEl = document.getElementById('fb-config');
    if (!pane || !configEl) {
        return;
    }

    var cfg = JSON.parse(configEl.textContent);
    var S = cfg.strings;
    var summaryHome = pane.innerHTML;
    var sheet = window.matchMedia('(max-width: 1023.98px)');
    var cur = null; // the open editor: { d, hash, opener }
    var dirty = false;
    var token = 0;
    var tab = 'edit'; // the pane tab on screen: edit or preview
    var previewToken = 0;
    var shownIn = {}; // category names saved this visit, by summary key

    var SAVE_ACTIONS = { builtinField: 'form_builtin_field_post', field: 'field_categories_post', form: 'group_post' };

    function byId(id) {
        return document.getElementById(id);
    }

    function esc(text) {
        return String(text == null ? '' : text)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function announce(text) {
        var live = byId('cf-live');
        if (live) {
            live.textContent = text;
        }
    }

    function fail(text) {
        setJsMessage('error', text || S.ajaxError);
        announce(text || S.ajaxError);
    }

    // The quiet one-line message, as ui.php prints it.
    function quiet(text, attrs) {
        return osc.el('p', Object.assign({ 'class': 'fb-quiet', text: text }, attrs || {}));
    }

    // Puts a number in a count badge; zero is drawn muted.
    function setCount(badge, total) {
        if (badge) {
            badge.textContent = String(total);
            badge.classList.toggle('is-zero', total === 0);
        }
    }

    // Shows text in a .fb-save-note inside el; "Saved" fades after a moment.
    function note(el, text) {
        var out = el.querySelector('.fb-save-note');
        if (!out) {
            return;
        }
        clearTimeout(out.fbTimer);
        out.textContent = text;
        if (text === S.saved) {
            out.fbTimer = setTimeout(function () { out.textContent = ''; }, 2500);
        }
    }

    // POSTs to an ajax action with the CSRF query. Always resolves with the JSON reply; a reply
    // that is not JSON, or a network failure, resolves as { error }.
    function post(action, body) {
        return osc.postJson(cfg.base + '?page=ajax&action=' + action + '&' + cfg.csrf, body).then(function (reply) {
            return reply || { error: S.ajaxError };
        });
    }

    // post(), with a refused reply shown as an error and resolved as null.
    function send(action, body) {
        return post(action, body).then(function (reply) {
            if (!reply || reply.error) {
                fail(reply && (typeof reply.error === 'string' ? reply.error : reply.msg));
                return null;
            }
            return reply;
        });
    }

    // ---- what is open ------------------------------------------------------------------------

    function all(selector, test) {
        return Array.prototype.filter.call(document.querySelectorAll(selector), test);
    }

    function cardOfForm(id) {
        return all('.fb-card[data-fb-form]', function (c) { return c.dataset.fbForm === String(id); })[0] || null;
    }

    // Turns a row, a button with data-fb-edit, or { kind, id | builtin + name, form } into
    // { kind, id, builtin, name, row, card, opener }; null when nothing matches.
    function describe(target) {
        var d;
        if (target && target.nodeType === 1) {
            var row = target.closest('.fb-row');
            var edit = target.closest('[data-fb-edit]');
            var card = target.closest('.fb-card');
            if (row) {
                d = row.dataset.fieldId
                    ? { kind: 'field', id: row.dataset.fieldId }
                    : { kind: 'builtinField', builtin: row.dataset.fbBuiltin, name: row.dataset.fbField };
                d.row = row;
                d.card = card;
            } else if (edit) {
                d = { kind: 'form', id: edit.dataset.fbForm || (card && card.dataset.fbForm), opener: edit };
            }
        } else if (target) {
            d = Object.assign({}, target);
        }
        if (!d) {
            return null;
        }
        if (!d.row && d.kind === 'field') {
            var rows = all('.fb-row[data-field-id]', function (r) { return r.dataset.fieldId === String(d.id); });
            d.row = rows.filter(function (r) { return r.closest('.fb-card').dataset.fbForm === String(d.form); })[0] || rows[0] || null;
        } else if (!d.row && d.kind === 'builtinField') {
            d.row = all('.fb-row[data-fb-field]', function (r) {
                return r.dataset.fbBuiltin === d.builtin && r.dataset.fbField === d.name;
            })[0] || null;
        }
        d.card = d.card || (d.row && d.row.closest('.fb-card')) || (d.kind === 'form' ? cardOfForm(d.id) : null);
        d.opener = d.opener || (d.row && d.row.querySelector('.fb-open'));
        // The All fields page has no cards, so a field opens from its id alone.
        var cardless = !document.querySelector('.fb-card');
        if (d.kind === 'form' ? !d.id : !d.row && !(d.kind === 'field' && d.id && cardless)) {
            return null;
        }
        if (d.kind === 'builtinField') {
            d.hash = '#builtin-' + d.builtin + '-' + d.name;
        } else if (d.kind === 'field') {
            d.hash = '#field-' + d.id + (d.card && d.card.dataset.fbForm ? '-' + d.card.dataset.fbForm : '');
        } else {
            d.hash = '#form-' + d.id;
        }

        return d;
    }

    function fromHash(hash) {
        var field = /^#(field|form)-(\d+)(?:-(\d+))?$/.exec(hash);
        if (field) {
            return describe({ kind: field[1], id: field[2], form: field[3] });
        }
        var row = all('.fb-row[data-fb-field]', function (r) {
            return '#builtin-' + r.dataset.fbBuiltin + '-' + r.dataset.fbField === hash;
        })[0];

        return row ? describe(row) : null;
    }

    function setCollapsed(card, collapsed) {
        card.classList.toggle('is-collapsed', collapsed);
        var toggle = card.querySelector('.fb-toggle');
        if (toggle) {
            toggle.setAttribute('aria-expanded', String(!collapsed));
        }
    }

    function markSelected(row) {
        all('.fb-row.is-selected', function () { return true; }).forEach(function (r) {
            r.classList.remove('is-selected');
            r.querySelector('.fb-open').setAttribute('aria-expanded', 'false');
        });
        if (row) {
            row.classList.add('is-selected');
            row.querySelector('.fb-open').setAttribute('aria-expanded', 'true');
            setCollapsed(row.closest('.fb-card'), false);
        }
    }

    // A hash that only gains the form id (#field-3 to #field-3-10) is replaced, so Back still closes the editor.
    function setHash(hash) {
        if (location.hash === hash) {
            return;
        }
        if (location.hash !== '' && hash.indexOf(location.hash + '-') === 0) {
            history.replaceState(null, '', location.pathname + location.search + hash);
        } else {
            location.hash = hash;
        }
    }

    function clearHash() {
        if (cur && location.hash === cur.hash) {
            history.replaceState(null, '', location.pathname + location.search);
        }
    }

    // ---- the summary shown when nothing is open ---------------------------------------------

    function cardTitle(card) {
        return card.querySelector('.fb-card-title').childNodes[0].textContent.trim();
    }

    // "builtin-<id>" or "form-<id>": names a card's summary template and its nav link (#fb-<key>).
    function cardKey(card) {
        return card.dataset.fbBuiltin ? 'builtin-' + card.dataset.fbBuiltin : 'form-' + card.dataset.fbForm;
    }

    // The navigator links of a form, by its key. Links may carry the page address before the #.
    function navItems(key) {
        return all('.fb-nav-item', function (a) { return a.hash === '#fb-' + key; });
    }

    function summaryTemplate(key) {
        return all('template[data-fb-summary]', function (t) { return t.dataset.fbSummary === key; })[0] || null;
    }

    // The summary of the current form: its template, with the name and counts read from the card.
    // A form made on this visit has none, so it uses the blank form's.
    function refreshSummary() {
        var host = pane.querySelector('[data-fb-summary-host]');
        var card = document.querySelector('.fb-card.is-current') || document.querySelector('.fb-list > .fb-card');
        if (!host || !card) {
            return;
        }
        var key = cardKey(card);
        var tpl = summaryTemplate(key) || (card.dataset.fbForm ? summaryTemplate('form-0') : null);
        if (!tpl) {
            return;
        }
        host.replaceChildren(tpl.content.cloneNode(true));
        var line = host.querySelector('.fb-summary');
        var rows = card.querySelectorAll('.fb-row:not(.fb-row-slot)');
        var counts = String(osc.plural(S.fieldsN, rows.length)).replace('%d', rows.length) + ' · '
            + S.required.replace('%d', card.querySelectorAll('.fb-row .status-new').length);
        if (line) {
            line.replaceChildren(osc.el('b', { text: cardTitle(card) }), document.createTextNode(' · ' + counts));
        }
        var names = shownIn[key] || (tpl.dataset.fbSummary === key ? null : []);
        var sec = host.querySelector('.fb-sec');
        if (names && sec) {
            sec.querySelectorAll('.fb-chips, .fb-quiet').forEach(function (el) { el.remove(); });
            sec.appendChild(names.length
                ? osc.el('ul', { 'class': 'fb-chips' }, names.map(function (n) { return osc.el('li', { text: n }); }))
                : quiet(S.notShown));
        }
        // The Change link and the head's More actions open a custom form's editor; a built-in form has none.
        var change = host.querySelector('[data-fb-edit]');
        var more = pane.querySelector('.fb-pane-head .fb-more');
        if (change && card.dataset.fbForm) {
            change.dataset.fbForm = card.dataset.fbForm;
        }
        if (more && card.dataset.fbForm) {
            more.dataset.fbForm = card.dataset.fbForm;
        } else if (more) {
            delete more.dataset.fbForm;
        }
    }

    // Makes a card the one the nav, the summary and, on wide screens, the list follow.
    function setCurrent(card) {
        if (!card || card.classList.contains('is-current')) {
            return;
        }
        all('.fb-card.is-current', function () { return true; }).forEach(function (c) { c.classList.remove('is-current'); });
        card.classList.add('is-current');
        var key = cardKey(card);
        document.querySelectorAll('.fb-nav-item').forEach(function (item) {
            if (item.hash === '#fb-' + key) {
                item.setAttribute('aria-current', 'true');
            } else {
                item.removeAttribute('aria-current');
            }
        });
        refreshSummary();
        refreshPreview();
    }

    // Makes a form current. An open editor of another form closes first, after the poster agrees to drop unsaved
    // changes; on Keep editing nothing changes. True when the form is current now, false while the question is open.
    function switchTo(card) {
        if (!card || card.classList.contains('is-current')) {
            return !!card;
        }
        if (!cur || cur.d.card === card) {
            setCurrent(card);
            return true;
        }
        guard(function () {
            setCurrent(card);
            close({ noFocus: true });
        });
        return card.classList.contains('is-current');
    }

    // ---- the Edit and Preview tabs -------------------------------------------------------------

    // Which form the pane is about (the open editor's, else the current one) and the field to outline, as a query.
    function previewQuery() {
        var card = cur ? cur.d.card : document.querySelector('.fb-card.is-current') || document.querySelector('.fb-list > .fb-card');
        if (!card) {
            return '';
        }
        var on = cur && cur.d.kind === 'field' ? cur.d.id : cur && cur.d.kind === 'builtinField' ? cur.d.name : '';

        return (card.dataset.fbBuiltin ? 'builtin=' + encodeURIComponent(card.dataset.fbBuiltin) : 'form=' + encodeURIComponent(card.dataset.fbForm))
            + '&on=' + encodeURIComponent(on);
    }

    // Fills the panel with the preview of the pane's form, unless it already holds it.
    function loadPreview(panel) {
        var query = previewQuery();
        if (!query || panel.dataset.fbKey === query) {
            return;
        }
        panel.dataset.fbKey = query;
        var mine = ++previewToken;
        fetch(cfg.base + '?page=ajax&action=form_preview&' + query, { credentials: 'same-origin' }).then(function (r) {
            return r.text();
        }).then(function (html) {
            if (mine === previewToken && panel.isConnected) {
                panel.innerHTML = html;
            }
        }).catch(function () {
            if (mine === previewToken) {
                panel.dataset.fbKey = '';
                fail();
            }
        });
    }

    // Shows the Edit or the Preview panel. The editor stays in the page while hidden, so unsaved edits survive.
    function showTab(which) {
        var edit = byId('fb-panel-edit');
        var panel = byId('fb-panel-preview');
        if (!edit || !panel) {
            return;
        }
        tab = which;
        pane.querySelectorAll('[data-fb-tab]').forEach(function (t) {
            var on = t.dataset.fbTab === which;
            t.setAttribute('aria-selected', String(on));
            t.tabIndex = on ? 0 : -1;
        });
        edit.hidden = which !== 'edit';
        panel.hidden = which !== 'preview';
        if (which === 'preview') {
            loadPreview(panel);
        }
    }

    // The preview is read again: now when it is on screen, else the next time it is shown.
    function refreshPreview() {
        var panel = byId('fb-panel-preview');
        if (panel) {
            panel.dataset.fbKey = '';
            if (tab === 'preview') {
                showTab('preview');
            }
        }
    }

    // ---- opening and closing -----------------------------------------------------------------

    function lock(on) {
        document.body.style.overflow = on && sheet.matches ? 'hidden' : '';
    }

    // Runs go() now, or after the poster agrees to drop unsaved changes; keep() runs when they do not.
    function guard(go, keep) {
        if (!dirty) {
            go();
            return;
        }
        var dialog = byId('discardModal');
        var agreed = false;
        byId('discardSubmit').onclick = function () {
            agreed = true;
            dirty = false;
            dialog.close();
            go();
        };
        dialog.onclose = function () {
            if (!agreed && keep) {
                keep();
            }
        };
        dialog.showModal();
    }

    function editorUrl(d) {
        var url = cfg.base + '?page=ajax&' + cfg.csrf + '&action=';
        if (d.kind === 'builtinField') {
            return url + 'form_builtin_field&builtin=' + encodeURIComponent(d.builtin) + '&field=' + encodeURIComponent(d.name);
        }
        if (d.kind === 'field') {
            return url + 'field_categories_iframe&builder=1&id=' + encodeURIComponent(d.id)
                + '&form=' + encodeURIComponent(d.card ? d.card.dataset.fbForm || '' : '');
        }

        return url + 'group_categories_iframe&id=' + encodeURIComponent(d.id);
    }

    function load(d) {
        var mine = ++token;
        tab = 'edit';
        markSelected(d.row);
        setCurrent(d.card);
        cur = { d: d, hash: d.hash, opener: d.opener };
        setHash(d.hash);
        fetch(editorUrl(d), { credentials: 'same-origin' }).then(function (r) {
            return r.text();
        }).then(function (html) {
            if (mine === token) {
                show(html);
            }
        }).catch(function () {
            if (mine === token) {
                fail();
                close();
            }
        });
    }

    function open(target) {
        var d = describe(target);
        if (!d) {
            return;
        }
        if (cur && cur.hash === d.hash) {
            byId('fb-pane-title').focus();
            return;
        }
        guard(function () { load(d); });
    }

    function close(options) {
        var was = cur;
        token++;
        if (!(options && options.keepHash)) {
            clearHash();
        }
        cur = null;
        dirty = false;
        markSelected(null);
        pane.innerHTML = summaryHome;
        pane.classList.remove('is-open');
        lock(false);
        pane.dispatchEvent(new CustomEvent('fb-summary-shown'));
        refreshSummary();
        refreshPreview();
        var back = was && was.opener && was.opener.isConnected ? was.opener : was && was.d.card && was.d.card.querySelector('[data-fb-edit]');
        if (back && !(options && options.noFocus)) {
            back.focus();
        }
    }

    function show(html) {
        pane.innerHTML = html;
        var form = pane.querySelector('form.fb-form');
        if (!form) {
            fail(pane.textContent.trim());
            close();
            return;
        }
        dirty = false;
        pane.classList.add('is-open');
        lock(true);
        pane.dispatchEvent(new CustomEvent('fb-editor-shown'));
        applyRules(form);
        refreshFolds(form);
        shadow();
        byId('fb-pane-title').focus({ preventScroll: true });
    }

    // ---- inside an editor ----------------------------------------------------------------------

    // The footer gets a shadow while the body has more to scroll.
    function shadow() {
        var body = pane.querySelector('.fb-pane-body');
        var foot = pane.querySelector('.fb-pane-foot');
        if (body && foot) {
            foot.classList.toggle('is-over', body.scrollTop + body.clientHeight < body.scrollHeight - 1);
        }
    }

    // Shows what depends on the current choice: Required-only controls and per-type controls.
    function applyRules(form) {
        var mode = form.querySelector('input[name="mode"]:checked');
        if (mode) {
            form.querySelectorAll('[data-fb-when]').forEach(function (el) {
                el.hidden = el.dataset.fbWhen !== mode.value;
            });
        }
        var type = form.querySelector('[data-fb-type]');
        if (type) {
            form.querySelectorAll('[data-fb-types]').forEach(function (el) {
                el.hidden = el.dataset.fbTypes.split(' ').indexOf(type.value) < 0;
            });
        }
    }

    function foldValue(fold) {
        var named = function (name) { return fold.querySelector('[name="' + name + '"]'); };
        if (named('width')) {
            var width = fold.querySelector('[name="width"]:checked');
            var words = { '': S.autoWidth, full: S.fullWidth, half: S.halfWidth };
            var css = named('class').value.trim();

            return (words[width ? width.value : ''] || S.autoWidth) + ' · ' + (css || S.noClass);
        }
        if (named('rule_action')) {
            var action = named('rule_action').value;
            var field = named('rule_field');
            if (!action || !field.value) {
                return S.alwaysShown;
            }
            var op = named('rule_op');
            var shown = field.options[field.selectedIndex].text + ' ' + op.options[op.selectedIndex].text
                + (op.value === 'filled' ? '' : ' ' + named('rule_value').value);

            return S.rules[action].replace('%s', shown.trim());
        }
        if (named('b_hidden')) {
            return named('b_hidden').checked ? S.hiddenFromVisitors : S.visibleToVisitors;
        }
        if (named('group_slug')) {
            return named('group_slug').value;
        }

        return null;
    }

    function refreshFolds(form) {
        form.querySelectorAll('.fb-fold').forEach(function (fold) {
            var value = foldValue(fold);
            var out = fold.querySelector('.fb-fold-value');
            if (value !== null && out) {
                out.textContent = value;
            }
        });
    }

    function showLocale(select) {
        var scope = select.closest('.fb-sec') || pane;
        scope.querySelectorAll('[data-fb-locale]').forEach(function (el) {
            el.hidden = el.dataset.fbLocale !== select.value;
        });
    }

    // ---- saving ------------------------------------------------------------------------------

    function retitle(text) {
        if (text) {
            byId('fb-pane-title').textContent = text;
        }
    }

    function fromHtml(html) {
        var holder = document.createElement('template');
        holder.innerHTML = html.trim();
        return holder.content.firstElementChild;
    }

    // The page's <template id> with each __key__ replaced by its escaped value; null when the page has no such template.
    function fromTemplate(id, values) {
        var tpl = byId(id);
        if (!tpl) {
            return null;
        }
        var html = tpl.innerHTML;
        Object.keys(values).forEach(function (key) {
            html = html.split('__' + key + '__').join(esc(values[key]));
        });
        return fromHtml(html);
    }

    // Gives row the name, type, pill and sub line of fresh. A built-in row loses its sub line when fresh has none.
    function patchRow(row, fresh) {
        row.classList.toggle('is-off', fresh.classList.contains('is-off'));
        row.querySelector('.fb-name b').textContent = fresh.querySelector('.fb-name b').textContent;
        var sub = fresh.querySelector('.fb-name small');
        var old = row.querySelector('.fb-name small');
        if (!sub && old && row.dataset.fbField) {
            old.remove();
        }
        if (sub) {
            if (old) {
                old.textContent = sub.textContent;
            } else {
                row.querySelector('.fb-name').appendChild(sub.cloneNode(true));
            }
        }
        row.querySelector('.fb-type').textContent = fresh.querySelector('.fb-type').textContent;
        row.querySelector('.fb-type + *').replaceWith(fresh.querySelector('.fb-type + *').cloneNode(true));
    }

    // Patches every row the reply's row stands for.
    function replaceRow(html) {
        var fresh = fromHtml(html);
        if (!fresh) {
            return;
        }
        var id = fresh.dataset.fieldId;
        var rows = id
            ? all('.fb-row[data-field-id]', function (r) { return r.dataset.fieldId === id; })
            : all('.fb-row[data-fb-field]', function (r) {
                return r.dataset.fbBuiltin === fresh.dataset.fbBuiltin && r.dataset.fbField === fresh.dataset.fbField;
            });
        rows.forEach(function (row) { patchRow(row, fresh); });
    }

    // A saved custom field's entry in the Add field list takes the reply's name, type and row.
    function fieldSaved(reply) {
        (cfg.fields || []).forEach(function (f) {
            if (String(f.id) === String(reply.field_id)) {
                var row = fromHtml(f.row);
                patchRow(row, fromHtml(reply.row));
                f.row = row.outerHTML;
                f.name = reply.text;
                f.type = reply.type_label;
            }
        });
        document.dispatchEvent(new CustomEvent('fb:field-saved', {
            detail: { id: String(reply.field_id), name: reply.text, type: reply.type_label, filter: !!reply.filter }
        }));
    }

    // A form's categories on its card and navigator item, and in its summary.
    function showCategories(id, names) {
        shownIn['form-' + id] = names;
        var card = cardOfForm(id);
        if (card) {
            var cats = card.querySelector('.fb-cats');
            cats.classList.toggle('is-none', names.length === 0);
            cats.querySelector('.fb-cats-names').textContent = S.shownOn + ': ' + names.slice(0, 3).join(', ');
            cats.querySelector('.fb-cats-more').textContent = names.length > 3 ? ' +' + (names.length - 3) : '';
        }
        // A form shown nowhere gets the warning icon and line of the page's blank nav item.
        var blank = fromTemplate('fb-tpl-nav', {});
        navItems('form-' + id).forEach(function (a) {
            var name = a.querySelector('.fb-nav-name');
            var warned = name.querySelector('.fb-warn');
            if (names.length > 0 && warned) {
                name.querySelectorAll('.fb-warn, small').forEach(function (el) { el.remove(); });
            } else if (names.length === 0 && !warned && blank) {
                name.append(blank.querySelector('.fb-warn'), blank.querySelector('.fb-nav-name small'));
            }
        });
    }

    // A form's card, nav item and summary after its name or categories were saved.
    function formSaved(form, reply) {
        var id = form.querySelector('[name="id"]').value;
        var card = cardOfForm(id);
        showCategories(id, Array.prototype.map.call(form.querySelectorAll('input[name="categories[]"]:checked'), function (box) {
            return cfg.catNames[box.value];
        }).filter(Boolean));
        cfg.forms[id] = reply.text;
        if (card) {
            card.querySelector('.fb-card-title').childNodes[0].textContent = reply.text + ' ';
        }
        navItems('form-' + id).forEach(function (a) {
            a.querySelector('.fb-nav-name').childNodes[0].textContent = reply.text;
        });
    }

    function save(form) {
        if (!form.reportValidity()) {
            return;
        }
        var kind = form.dataset.fbEditor;
        var button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        note(form, S.saving);
        send(SAVE_ACTIONS[kind], new FormData(form)).then(function (reply) {
            button.disabled = false;
            if (!reply) {
                note(form, '');
                return;
            }
            dirty = false;
            refreshPreview();
            if (kind === 'builtinField') {
                replaceRow(reply.chip);
                retitle(cur.d.row.querySelector('.fb-name b').textContent);
            } else if (kind === 'field') {
                replaceRow(reply.row);
                fieldSaved(reply);
                retitle(reply.text);
            } else {
                formSaved(form, reply);
                retitle(reply.text);
            }
            note(form, S.saved);
            announce(S.saved);
        });
    }

    // ---- wiring ------------------------------------------------------------------------------

    document.addEventListener('click', function (e) {
        var tabButton = e.target.closest('[data-fb-tab]');
        if (tabButton) {
            showTab(tabButton.dataset.fbTab);
            return;
        }
        var opener = e.target.closest('.fb-open, [data-fb-edit]');
        if (opener) {
            e.preventDefault();
            open(opener);
        } else if (e.target.closest('.fb-cancel, .fb-x, .fb-back')) {
            guard(close);
        }
    });

    pane.addEventListener('submit', function (e) {
        if (e.target.matches('form.fb-form')) {
            e.preventDefault();
            save(e.target);
        }
    });

    pane.addEventListener('input', function (e) {
        var form = e.target.closest('form.fb-form');
        if (form && e.target.name) {
            dirty = true;
        }
        if (form) {
            refreshFolds(form);
        }
    });

    pane.addEventListener('change', function (e) {
        var form = e.target.closest('form.fb-form');
        if (!form) {
            return;
        }
        if (e.target.matches('[data-fb-lang]')) {
            showLocale(e.target);
            return;
        }
        if (e.target.name) {
            dirty = true;
        }
        applyRules(form);
        refreshFolds(form);
    });

    // Arrow keys, Home and End move between the two tabs.
    pane.addEventListener('keydown', function (e) {
        if (e.target.closest('[data-fb-tab]') && /^(Arrow(Left|Right)|Home|End)$/.test(e.key)) {
            e.preventDefault();
            var next = e.key === 'ArrowRight' || e.key === 'End' ? 'preview' : 'edit';
            showTab(next);
            pane.querySelector('[data-fb-tab="' + next + '"]').focus();
        }
    });

    pane.addEventListener('scroll', shadow, true);
    pane.addEventListener('toggle', shadow, true);
    window.addEventListener('resize', shadow);
    sheet.addEventListener('change', function () { lock(!!cur); });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && cur && pane.contains(e.target) && !document.querySelector('dialog[open]')) {
            e.preventDefault();
            guard(close);
        }
    });

    window.addEventListener('hashchange', function () {
        var d = fromHash(location.hash);
        if (cur && location.hash === cur.hash) {
            return;
        }
        if (cur && location.hash === '') {
            guard(function () { close({ keepHash: true }); }, function () { history.replaceState(null, '', cur.hash); });
        } else if (d) {
            guard(function () { load(d); }, function () { history.replaceState(null, '', cur ? cur.hash : location.pathname + location.search); });
        }
    });

    window.oscForms = {
        config: cfg,
        post: post,
        send: send,
        announce: announce,
        note: note,
        quiet: quiet,
        setCount: setCount,
        fromHtml: fromHtml,
        fromTemplate: fromTemplate,
        open: open,
        close: function () { close(); },
        showCategories: showCategories,
        cardKey: cardKey,
        navItems: navItems,
        setCurrent: setCurrent,
        switchTo: switchTo,
        setCollapsed: setCollapsed,
        refreshSummary: refreshSummary,
        refreshPreview: refreshPreview
    };

    var first = fromHash(location.hash);
    if (first) {
        load(first);
    }
}());

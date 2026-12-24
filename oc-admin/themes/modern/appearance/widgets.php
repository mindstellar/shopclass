<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// The widget editor now opens inline in this page, so the editor's dependencies
// have to be present here rather than only on the standalone add/edit screen.
osc_enqueue_script('tiny_mce');
osc_enqueue_script('sortablejs');

osc_admin_page(array(
    'section' => __('Appearance'),
    'heading' => __('Manage Widgets'),
    'title'   => __('Appearance'),
    'docs'    => 'use/themes-and-widgets/#widgets',
    'help'    => __("Modify your site's header or footer here."),
));

osc_current_admin_theme_path('parts/header.php'); ?>
<?php
// Palette of available widget types, grouped by source. "Legacy" sorts last: the
// raw-markup escape hatch should be reachable but never the obvious first pick.
$paletteTypes = array();
foreach (osc_widget_types() as $typeId => $typeSpec) {
    if (osc_is_moderator() && isset($typeSpec['capability']) && $typeSpec['capability'] === 'super_admin') {
        continue;
    }
    // Layout blocks belong to the Page builder, never to a widget section.
    if (!empty($typeSpec['builder'])) {
        continue;
    }
    $paletteTypes[$typeSpec['group']][$typeId] = $typeSpec;
}
uksort($paletteTypes, static function ($a, $b) {
    if ($a === 'Legacy') {
        return 1;
    }
    if ($b === 'Legacy') {
        return -1;
    }
    return strcasecmp($a, $b);
});
$locations = osc_widget_locations();

// Sections that still hold widgets but which the active theme no longer declares.
// Switching theme (or disabling a plugin that registered an area) does not delete
// the widgets — it just leaves them with nowhere to render, silently. They are
// listed after the live sections, marked unavailable, so they can be moved or
// removed rather than quietly doing nothing.
$sections = array();
foreach ($locations as $slug => $spec) {
    $sections[$slug] = $spec + array('orphan' => false);
}
foreach (Widget::getInstance()->distinctLocations() as $stored) {
    if (isset($sections[$stored])) {
        continue;
    }
    // "page.<id>" holds a page builder page's blocks: they are edited on that page, so they are not
    // a section here. Only blocks of a page that is gone are listed, so they can be removed.
    if (strpos($stored, 'page.') === 0) {
        $pageId = (int)substr($stored, 5);
        if ($pageId > 0 && !empty(Page::getInstance()->findByPrimaryKey($pageId))) {
            continue;
        }
    }
    $sections[$stored] = array('label' => sprintf(__('Unused: %s'), $stored), 'description' => '', 'orphan' => true);
}
?>
<?php osc_admin_body_open(array('id' => 'appearance-page', 'class' => 'appearance')); ?>
<?php if ($locations === array()) { ?>
    <?php osc_admin_empty(array('title' => __('The current theme does not declare any widget sections.'))); ?>
<?php } else { ?>
<div class="widgets-builder">
    <?php if (AdminThemes::getInstance()->supports('builder-links')) { ?>
        <nav class="osc-section-links osc-builder-links" aria-label="<?php echo osc_esc_html(__('On this page')); ?>">
            <a href="#<?php echo osc_esc_html(\mindstellar\admin\ui\Form::anchor(__('Available widgets'))); ?>"><?php _e('Available widgets'); ?></a>
        </nav>
    <?php } ?>
    <div class="widgets-builder-grid">

        <?php osc_admin_section(__('Sections'), array(
            'class' => 'widgets-col',
            'intro' => __('Each section is a place your theme renders widgets. Drag a type in from the right, and drag widgets to reorder them or move them between sections.'),
        )); ?>

            <?php foreach ($sections as $location => $section) {
                $isOrphan = $section['orphan'];
                $widgets  = Widget::getInstance()->findByLocation($location); ?>
                <div class="form-card widget-section<?php echo $isOrphan ? ' is-unavailable' : ''; ?>"
                     data-location="<?php echo osc_esc_html($location); ?>" data-label="<?php echo osc_esc_html($section['label']); ?>"<?php echo $isOrphan ? ' data-unavailable="1"' : ''; ?>>
                    <div class="form-card-head">
                        <button type="button" class="form-card-toggle" aria-expanded="true"
                                aria-label="<?php echo osc_esc_html(__('Collapse or expand this section')); ?>"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                        <div class="form-card-heading">
                            <span class="form-card-title"><?php echo osc_esc_html($section['label']); ?></span>
                            <?php if ($section['description'] !== '') { ?>
                                <span class="form-card-cats"><?php echo osc_esc_html($section['description']); ?></span>
                            <?php } ?>
                            <?php if ($isOrphan) { ?>
                                <span class="form-card-cats is-unattached">
                                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                                    <?php _e('Your theme no longer has this section — these widgets are not shown on the site. Move them somewhere else, or delete them.'); ?>
                                </span>
                            <?php } ?>
                        </div>
                        <span class="form-card-actions">
                            <span class="form-card-status" role="status" aria-live="polite"></span>
                            <?php if (!$isOrphan) { ?>
                                <span class="widget-count"><?php
                                    printf(osc_esc_html(_n('%d widget', '%d widgets', count($widgets))), count($widgets)); ?></span>
                            <?php } ?>
                        </span>
                    </div>

                    <ul class="widget-list js-widget-sortable" data-location="<?php echo osc_esc_html($location); ?>">
                        <?php foreach ($widgets as $w) {
                            $wid   = (int)$w['pk_i_id'];
                            $allTypes = osc_widget_types();
                            $type     = (!empty($w['s_type']) && isset($allTypes[$w['s_type']]))
                                ? $allTypes[$w['s_type']]
                                : null;
                            $label = $w['s_description'] !== '' ? $w['s_description'] : sprintf(__('Widget %d'), $wid);
                            $canHide = $type !== null && !(osc_is_moderator() && $type['capability'] === 'super_admin');
                            $rowCfg  = $type !== null ? json_decode((string)$w['s_config'], true) : null;
                            $hidden  = $canHide && is_array($rowCfg) && !\mindstellar\widgets\WidgetConfig::enabled($rowCfg); ?>
                            <li class="field-chip widget-row<?php echo $hidden ? ' is-hidden' : ''; ?>" data-widget-id="<?php echo $wid; ?>"<?php echo $type !== null && !empty($type['locations']) ? ' data-locations="' . osc_esc_html(implode(' ', $type['locations'])) . '"' : ''; ?>>
                                <div class="field-chip-row">
                                    <button type="button" class="chip-grip widget-drag-handle" draggable="true" tabindex="0"
                                            title="<?php echo osc_esc_html(__('Drag to reorder or move, or focus and use the arrow keys')); ?>"
                                            aria-label="<?php echo osc_esc_html(sprintf(__('Reorder %s'), $label)); ?>"><i class="bi bi-grip-vertical" aria-hidden="true"></i></button>
                                    <span class="chip-name" title="<?php echo osc_esc_html($label); ?>"><?php echo osc_esc_html($label); ?></span>
                                    <span class="chip-type"><?php echo osc_esc_html($type !== null ? $type['label'] : __('Custom HTML')); ?></span>
                                    <span class="chip-actions">
                                        <?php if ($canHide) { ?>
                                            <button type="button" class="chip-btn js-widget-toggle"
                                                    data-widget-id="<?php echo $wid; ?>"
                                                    aria-pressed="<?php echo $hidden ? 'true' : 'false'; ?>"
                                                    title="<?php echo osc_esc_html($hidden ? __('Show widget') : __('Hide widget')); ?>"
                                                    aria-label="<?php echo osc_esc_html($hidden ? sprintf(__('Show %s'), $label) : sprintf(__('Hide %s'), $label)); ?>"><i class="bi <?php echo $hidden ? 'bi-eye-slash-fill' : 'bi-eye-fill'; ?>" aria-hidden="true"></i></button>
                                        <?php } ?>
                                        <button type="button" class="chip-btn js-widget-edit"
                                                data-widget-id="<?php echo $wid; ?>"
                                                data-location="<?php echo osc_esc_html($location); ?>"
                                                title="<?php echo osc_esc_html(__('Edit widget')); ?>"
                                                aria-label="<?php echo osc_esc_html(__('Edit widget')); ?>"><i class="bi bi-pencil-fill" aria-hidden="true"></i></button>
                                        <button type="button" class="chip-btn chip-danger chip-btn-text"
                                                onclick="return delete_dialog('<?php echo $wid; ?>');"
                                                title="<?php echo osc_esc_html(__('Delete widget')); ?>"
                                                aria-label="<?php echo osc_esc_html(sprintf(__('Delete %s'), $label)); ?>"><i class="bi bi-trash" aria-hidden="true"></i><span><?php _e('Delete'); ?></span></button>
                                    </span>
                                </div>
                                <div class="field-chip-editor edit" hidden></div>
                            </li>
                        <?php } ?>
                    </ul>
                    <?php if (!$isOrphan) { ?>
                        <div class="form-empty js-widget-empty"<?php echo count($widgets) > 0 ? ' style="display:none"' : ''; ?>><span><?php
                            _e('Drop a widget type here'); ?></span></div>
                    <?php } ?>
                    <div class="widget-reorder-error alert alert-danger py-1 px-2 small d-none" role="alert"></div>
                </div>
            <?php } ?>
        <?php osc_admin_section_close(); ?>

        <?php osc_admin_section(__('Available widgets'), array(
            'class' => 'widgets-palette-col',
            'intro' => __('Drag a type into a section on the left to add it there. You can place the same type as many times as you like.'),
        )); ?>

            <?php foreach ($paletteTypes as $group => $types) { ?>
                <div class="palette-group">
                    <h4 class="palette-group-title"><?php echo osc_esc_html(__($group)); ?></h4>
                    <ul class="palette-list js-widget-palette">
                        <?php foreach ($types as $typeId => $typeSpec) { ?>
                            <li class="field-chip widget-type" data-type-id="<?php echo osc_esc_html($typeId); ?>"<?php echo !empty($typeSpec['locations']) ? ' data-locations="' . osc_esc_html(implode(' ', $typeSpec['locations'])) . '"' : ''; ?>>
                                <div class="field-chip-row">
                                    <button type="button" class="chip-grip" draggable="true" tabindex="-1"
                                            title="<?php echo osc_esc_html(__('Drag into a section')); ?>" aria-hidden="true"><i class="bi bi-grip-vertical"></i></button>
                                    <span class="chip-name"><?php echo osc_esc_html($typeSpec['label']); ?></span>
                                    <span class="chip-actions">
                                        <button type="button" class="chip-btn js-widget-place"
                                                data-type-id="<?php echo osc_esc_html($typeId); ?>"
                                                aria-haspopup="true" aria-expanded="false"
                                                title="<?php echo osc_esc_html(__('Add to a section')); ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
                                    </span>
                                </div>
                                <?php if ($typeSpec['description'] !== '') { ?>
                                    <p class="palette-type-desc"><?php echo osc_esc_html($typeSpec['description']); ?></p>
                                <?php } ?>
                                <div class="cf-add-menu js-place-menu" role="menu" hidden></div>
                            </li>
                        <?php } ?>
                    </ul>
                </div>
            <?php } ?>
        <?php osc_admin_section_close(); ?>

    </div>
</div>
<?php } ?>
<?php osc_admin_body_close(); ?>
<?php osc_admin_confirm_dialog(array(
    'id'         => 'deleteModal',
    'method'     => 'post',
    'fields'     => array('page' => 'appearance', 'action' => 'delete_widget', 'id' => ''),
    'title'      => __('Delete widget'),
    'text'       => __('This removes the widget from its section immediately and cannot be undone.'),
    'confirm'    => __('Delete'),
    'confirm_id' => 'deleteSubmit',
)); ?>
<script type="text/javascript">
    function delete_dialog(id) {
        var deleteModal = document.getElementById('deleteModal');
        var input = deleteModal.querySelector("input[name='id']");
        if (input) { input.value = id; }
        deleteModal.showModal();
        return false;
    }
</script>
<script type="text/javascript">
(function () {
    var ADMIN = '<?php echo osc_admin_base_url(true); ?>';
    var CSRF  = '<?php echo osc_csrf_token_url(); ?>';
    var TXT   = {
        saving:  '<?php echo osc_esc_js(__('Saving…')); ?>',
        saved:   '<?php echo osc_esc_js(__('Saved')); ?>',
        failed:  '<?php echo osc_esc_js(__('Could not save the new order. Reload and try again.')); ?>',
        loading: '<?php echo osc_esc_js(__('Loading…')); ?>',
        moved:   '<?php echo osc_esc_js(__('Moved to position %1$d of %2$d in %3$s.')); ?>',
        pick:    '<?php echo osc_esc_js(__('Add to which section?')); ?>',
        toggleFailed: '<?php echo osc_esc_js(__('Could not change the widget. Reload and try again.')); ?>',
        show:    '<?php echo osc_esc_js(__('Show widget')); ?>',
        hide:    '<?php echo osc_esc_js(__('Hide widget')); ?>',
        del:      '<?php echo osc_esc_js(__('Delete widget')); ?>',
        delShort: '<?php echo osc_esc_js(__('Delete')); ?>',
        misfit:  '<?php echo osc_esc_js(__('This widget cannot be placed in that section.')); ?>',
        count:   '<?php echo osc_esc_js(_n('%d widget', '%d widgets', 2)); ?>',
        reorder: '<?php echo osc_esc_js(__('Reorder %s')); ?>',
        dragHint: '<?php echo osc_esc_js(__('Drag to reorder or move, or focus and use the arrow keys')); ?>',
        edit:    '<?php echo osc_esc_js(__('Edit widget')); ?>',
        delOne:  '<?php echo osc_esc_js(__('Delete %s')); ?>',
        hideOne: '<?php echo osc_esc_js(__('Hide %s')); ?>',
        showOne: '<?php echo osc_esc_js(__('Show %s')); ?>'
    };
    var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');

    // data-locations is a space-separated list of sections a typed widget fits; absent means all.
    function fits(el, location) {
        var list = el.getAttribute('data-locations');
        return !list || list.split(' ').indexOf(location) !== -1;
    }

    function announce(msg) {
        var live = document.getElementById('widgets-live');
        if (live) { live.textContent = msg; }
    }

    function sectionOf(el) { return el.closest('.widget-section'); }
    function listOf(section) { return section.querySelector('.js-widget-sortable'); }
    function idsOf(list) {
        return Array.prototype.map.call(list.querySelectorAll(':scope > .widget-row'),
            function (li) { return li.getAttribute('data-widget-id'); });
    }

    function setStatus(section, state) {
        var el = section.querySelector('.form-card-status');
        if (!el) { return; }
        if (el._t) { clearTimeout(el._t); el._t = null; }
        el.classList.remove('is-saving', 'is-saved');
        if (state === 'saving') { el.textContent = TXT.saving; el.classList.add('is-saving'); }
        else if (state === 'saved') {
            el.textContent = TXT.saved; el.classList.add('is-saved');
            el._t = setTimeout(function () { el.classList.remove('is-saved'); el.textContent = ''; }, 2500);
        } else { el.textContent = ''; }
    }

    function showError(section, message) {
        var box = section.querySelector('.widget-reorder-error');
        if (box) { box.textContent = message || TXT.failed; box.classList.remove('d-none'); }
    }
    function clearError(section) {
        var box = section.querySelector('.widget-reorder-error');
        if (box) { box.classList.add('d-none'); }
    }

    function refreshSection(section) {
        var list  = listOf(section);
        var count = list.querySelectorAll(':scope > .widget-row').length;
        var empty = section.querySelector('.js-widget-empty');
        if (empty) { empty.style.display = count > 0 ? 'none' : ''; }
        var badge = section.querySelector('.widget-count');
        if (badge) {
            badge.textContent = count === 1
                ? '<?php echo osc_esc_js(__('1 widget')); ?>'
                : TXT.count.replace('%d', count);
        }
    }

    // The order the server has, by section: { section, ids }.
    var saved = Array.prototype.map.call(document.querySelectorAll('.widget-section'), function (section) {
        return { section: section, ids: idsOf(listOf(section)) };
    });
    function savedOf(section) {
        return saved.find(function (entry) { return entry.section === section; });
    }

    function putBack() {
        var focused = document.activeElement;
        saved.forEach(function (entry) {
            var list = listOf(entry.section);
            entry.ids.forEach(function (id) {
                var row = document.querySelector('.widget-row[data-widget-id="' + id + '"]');
                if (row) { list.appendChild(row); }
            });
        });
        saved.forEach(function (entry) { refreshSection(entry.section); });
        if (focused && focused !== document.activeElement) { focused.focus(); }
    }

    // Persist the order of a section. `movedId` is set when the widget arrived from
    // another section, which also has to change its location — a plain reorder
    // deliberately refuses ids that do not already live here.
    // Saves run one after the other; a failed one puts the saved order back and drops the ones behind it.
    var saving  = Promise.resolve();
    var pending = 0;
    var round   = 0;
    function persist(section, movedId) {
        // Moving a row reloads a rich text editor in it, so no editor is open while an order is saved.
        closeEditors();
        var ids  = idsOf(listOf(section));
        var mine = round;
        var body = new URLSearchParams();
        body.set('location', section.getAttribute('data-location') || '');
        ids.forEach(function (id) { body.append('ids[]', id); });
        var action = 'reorder_widgets_post';
        if (movedId) { body.set('id', movedId); action = 'widget_move_post'; }

        setStatus(section, 'saving');
        pending++;
        saving = saving.then(function () {
            if (mine !== round) { setStatus(section, ''); return; }
            return fetch(ADMIN + '?page=appearance&action=' + action + '&' + CSRF, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body
            }).then(function (r) { return r.json(); }).catch(function () { return null; }).then(function (o) {
                if (o && o.error === 0) {
                    saved.forEach(function (entry) {
                        entry.ids = entry.ids.filter(function (id) { return id !== String(movedId); });
                    });
                    savedOf(section).ids = ids;
                    clearError(section);
                    setStatus(section, 'saved');
                    return;
                }
                round++;
                putBack();
                showError(section, o && o.message);
                setStatus(section, '');
            });
        }).then(function () { pending--; });
    }

    window.addEventListener('beforeunload', function (e) {
        if (pending) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // ---- Inline editor (opens in the widget's own row) ----------------------
    var opening = 0;
    function closeEditors() {
        opening++;
        document.querySelectorAll('.widget-row.is-editing').forEach(function (row) {
            row.classList.remove('is-editing');
            var slot = row.querySelector('.field-chip-editor');
            if (slot) { slot.hidden = true; slot.innerHTML = ''; }
        });
    }
    window.closeWidgetEditor = closeEditors;

    function openEditor(row, url) {
        var already = row.classList.contains('is-editing');
        closeEditors();
        if (already) { return; }
        var mine = opening;
        saving.then(function () { if (mine === opening) { showEditor(row, url); } });
    }

    function showEditor(row, url) {
        row.classList.add('is-editing');
        var slot = row.querySelector('.field-chip-editor');
        slot.hidden = false;
        slot.innerHTML = '<p class="cf-editor-loading">' + TXT.loading + '</p>';
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                slot.innerHTML = html;
                slot.querySelectorAll('script').forEach(function (old) {
                    var sc = document.createElement('script');
                    if (old.src) { sc.src = old.src; } else { sc.textContent = old.textContent; }
                    old.parentNode.replaceChild(sc, old);
                });
                slot.scrollIntoView({ behavior: reducedMotion && reducedMotion.matches ? 'instant' : 'smooth', block: 'nearest' });
                var first = slot.querySelector('input:not([type=hidden]), select, textarea');
                if (first) { first.focus({ preventScroll: true }); }
            });
    }

    function editUrl(id, location) {
        return ADMIN + '?page=appearance&action=edit_widget&inline=1&id=' + encodeURIComponent(id)
            + '&location=' + encodeURIComponent(location);
    }

    // ---- Creating a widget from a type -------------------------------------
    function createIn(section, typeId, index) {
        var body = new URLSearchParams();
        body.set('location', section.getAttribute('data-location') || '');
        body.set('s_type', typeId);
        setStatus(section, 'saving');
        return fetch(ADMIN + '?page=appearance&action=widget_create_post&' + CSRF, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body
        }).then(function (r) { return r.json(); }).then(function (o) {
            if (!o || o.error !== 0) { showError(section, o && o.message); setStatus(section, ''); return null; }
            var list = listOf(section);
            var li = document.createElement('li');
            li.className = 'field-chip widget-row';
            li.setAttribute('data-widget-id', o.id);
            li.innerHTML = ''
                + '<div class="field-chip-row">'
                + '  <button type="button" class="chip-grip widget-drag-handle" draggable="true" tabindex="0"><i class="bi bi-grip-vertical" aria-hidden="true"></i></button>'
                + '  <span class="chip-name"></span>'
                + '  <span class="chip-type"></span>'
                + '  <span class="chip-actions">'
                + '    <button type="button" class="chip-btn js-widget-toggle" aria-pressed="false"><i class="bi bi-eye-fill" aria-hidden="true"></i></button>'
                + '    <button type="button" class="chip-btn js-widget-edit"><i class="bi bi-pencil-fill" aria-hidden="true"></i></button>'
                + '    <button type="button" class="chip-btn chip-danger chip-btn-text"><i class="bi bi-trash" aria-hidden="true"></i><span></span></button>'
                + '  </span>'
                + '</div>'
                + '<div class="field-chip-editor edit" hidden></div>';
            var label = o.description;
            var name = li.querySelector('.chip-name');
            name.textContent = label;
            name.title = label;
            li.querySelector('.chip-type').textContent = o.type_label || label;
            var grip = li.querySelector('.chip-grip');
            grip.title = TXT.dragHint;
            grip.setAttribute('aria-label', TXT.reorder.replace('%s', label));
            var tgl = li.querySelector('.js-widget-toggle');
            tgl.dataset.widgetId = o.id;
            tgl.title = TXT.hide;
            tgl.setAttribute('aria-label', TXT.hideOne.replace('%s', label));
            var edt = li.querySelector('.js-widget-edit');
            edt.dataset.widgetId = o.id;
            edt.dataset.location = section.getAttribute('data-location') || '';
            edt.title = TXT.edit;
            edt.setAttribute('aria-label', TXT.edit);
            var del = li.querySelector('.chip-danger');
            del.title = TXT.del;
            del.setAttribute('aria-label', TXT.delOne.replace('%s', label));
            del.querySelector('span').textContent = TXT.delShort;
            del.addEventListener('click', function () { delete_dialog(String(o.id)); });
            var ref = (typeof index === 'number') ? list.children[index] : null;
            list.insertBefore(li, ref || null);
            refreshSection(section);
            // The server puts a new widget last.
            savedOf(section).ids.push(String(o.id));
            persist(section, o.id);
            // A fresh widget has no configuration yet, so go straight to its editor.
            openEditor(li, editUrl(o.id, section.getAttribute('data-location') || ''));
            return li;
        });
    }

    // ---- Drag and drop ------------------------------------------------------
    // sortablejs is enqueued into the footer, so it does not exist yet while this
    // script is parsed — initialising here directly silently did nothing.
    function ready(fn) {
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
        else { fn(); }
    }

    ready(function initDragAndDrop() {
    {
        // The palette is a clone source of TYPES; dropping one creates a widget.
        document.querySelectorAll('.js-widget-palette').forEach(function (pal) {
            osc.sortable(pal, {
                group: { name: 'widgets', pull: 'clone', put: false },
                sort: false, handle: '.chip-grip', ghostClass: 'chip-ghost'
            });
        });

        document.querySelectorAll('.js-widget-sortable').forEach(function (list) {
            var section = sectionOf(list);
            if (section.hasAttribute('data-unavailable')) {
                // A section the theme no longer has: you may drag widgets OUT of it,
                // but putting more in would be adding to something invisible.
                osc.sortable(list, {
                    group: { name: 'widgets', pull: true, put: false },
                    handle: '.chip-grip', ghostClass: 'chip-ghost',
                    onStart: closeEditors,
                    onRemove: function () { refreshSection(section); }
                });
                return;
            }
            osc.sortable(list, {
                group: {
                    name: 'widgets',
                    put: function (to, from, dragEl) {
                        var ok = fits(dragEl, section.getAttribute('data-location') || '');
                        if (!ok) { showError(section, TXT.misfit); }
                        return ok;
                    }
                },
                handle: '.chip-grip', ghostClass: 'chip-ghost',
                onStart: closeEditors,
                onAdd: function (evt) {
                    var el = evt.item;
                    if (el.classList.contains('widget-type')) {
                        // A type was dropped: replace the clone with a real widget.
                        var index = Array.prototype.indexOf.call(list.children, el);
                        el.remove();
                        createIn(section, el.getAttribute('data-type-id'), index);
                        return;
                    }
                    refreshSection(section);
                    persist(section, el.getAttribute('data-widget-id'));
                },
                onRemove: function () { refreshSection(section); },
                onUpdate: function () { persist(section); }
            });
        });
    }
    });

    // ---- Clicks --------------------------------------------------------------
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.js-widget-toggle');
        if (toggle) {
            e.preventDefault();
            var trow = toggle.closest('.widget-row');
            var tsec = sectionOf(toggle);
            var tbody = new URLSearchParams();
            tbody.set('id', toggle.dataset.widgetId);
            fetch(ADMIN + '?page=appearance&action=widget_toggle_post&' + CSRF, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: tbody
            }).then(function (r) { return r.json(); }).then(function (o) {
                if (!o || o.error !== 0) { throw new Error('toggle'); }
                var hidden = !o.enabled;
                trow.classList.toggle('is-hidden', hidden);
                toggle.setAttribute('aria-pressed', hidden ? 'true' : 'false');
                toggle.title = hidden ? TXT.show : TXT.hide;
                var tname = trow.querySelector('.chip-name');
                toggle.setAttribute('aria-label', (hidden ? TXT.showOne : TXT.hideOne).replace('%s', tname ? tname.textContent : ''));
                var icon = toggle.querySelector('i');
                if (icon) { icon.className = 'bi ' + (hidden ? 'bi-eye-slash-fill' : 'bi-eye-fill'); }
                clearError(tsec);
            }).catch(function () {
                var box = tsec.querySelector('.widget-reorder-error');
                if (box) { box.textContent = TXT.toggleFailed; box.classList.remove('d-none'); }
            });
            return;
        }
        var edit = e.target.closest('.js-widget-edit');
        if (edit) {
            e.preventDefault();
            openEditor(edit.closest('.widget-row'), editUrl(edit.dataset.widgetId, edit.dataset.location));
            return;
        }

        // Keyboard/touch path for placing a type without dragging.
        var place = e.target.closest('.js-widget-place');
        if (place) {
            e.preventDefault();
            var chip = place.closest('.widget-type');
            var menu = chip.querySelector('.js-place-menu');
            document.querySelectorAll('.js-place-menu').forEach(function (m) { if (m !== menu) { m.hidden = true; } });
            if (!menu.hidden) { menu.hidden = true; place.setAttribute('aria-expanded', 'false'); return; }
            menu.innerHTML = '';
            document.querySelectorAll('.widget-section:not([data-unavailable])').forEach(function (sec) {
                if (!fits(chip, sec.getAttribute('data-location'))) { return; }
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'cf-add-item';
                item.setAttribute('role', 'menuitem');
                item.textContent = sec.getAttribute('data-label') || sec.getAttribute('data-location');
                item.addEventListener('click', function () {
                    menu.hidden = true;
                    place.setAttribute('aria-expanded', 'false');
                    createIn(sec, chip.getAttribute('data-type-id'));
                });
                menu.appendChild(item);
            });
            menu.hidden = false;
            place.setAttribute('aria-expanded', 'true');
            var first = menu.querySelector('.cf-add-item');
            if (first) { first.focus(); }
            return;
        }
        if (!e.target.closest('.js-place-menu')) {
            document.querySelectorAll('.js-place-menu').forEach(function (m) { m.hidden = true; });
            document.querySelectorAll('.js-widget-place').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
        }

        // Collapse / expand a section.
        var toggle = e.target.closest('.form-card-toggle');
        if (toggle) {
            var sec = toggle.closest('.widget-section');
            var collapsed = !sec.classList.contains('is-collapsed');
            sec.classList.toggle('is-collapsed', collapsed);
            toggle.setAttribute('aria-expanded', String(!collapsed));
            try {
                var store = JSON.parse(localStorage.getItem('widget_collapsed_sections') || '[]');
                var key = sec.getAttribute('data-location');
                var i = store.indexOf(key);
                if (collapsed && i === -1) { store.push(key); }
                if (!collapsed && i !== -1) { store.splice(i, 1); }
                localStorage.setItem('widget_collapsed_sections', JSON.stringify(store));
            } catch (err) { /* private mode: collapsing still works, it just will not persist */ }
        }
    });

    // ---- Keyboard reordering (kept from the table version) -------------------
    document.addEventListener('keydown', function (e) {
        var grip = e.target.closest('.chip-grip');
        if (!grip) { return; }
        var row = grip.closest('.widget-row');
        var list = row ? row.closest('.js-widget-sortable') : null;
        if (!list) { return; }
        var moved = false;
        if (e.key === 'ArrowUp' && row.previousElementSibling) { list.insertBefore(row, row.previousElementSibling); moved = true; }
        else if (e.key === 'ArrowDown' && row.nextElementSibling) { list.insertBefore(row.nextElementSibling, row); moved = true; }
        else if (e.key === 'Home' && row !== list.firstElementChild) { list.insertBefore(row, list.firstElementChild); moved = true; }
        else if (e.key === 'End' && row !== list.lastElementChild) { list.appendChild(row); moved = true; }
        else { return; }
        e.preventDefault();
        if (!moved) { return; }
        closeEditors();
        grip.focus();
        var section = sectionOf(list);
        var rows = list.querySelectorAll(':scope > .widget-row');
        var pos = Array.prototype.indexOf.call(rows, row) + 1;
        announce(TXT.moved.replace('%1$d', pos).replace('%2$d', rows.length)
            .replace('%3$s', section.getAttribute('data-label') || section.getAttribute('data-location')));
        persist(section);
    });

    // Restore collapsed sections.
    document.addEventListener('DOMContentLoaded', function () {
        var store = [];
        try { store = JSON.parse(localStorage.getItem('widget_collapsed_sections') || '[]'); } catch (err) { store = []; }
        document.querySelectorAll('.widget-section').forEach(function (sec) {
            if (store.indexOf(sec.getAttribute('data-location')) !== -1) {
                sec.classList.add('is-collapsed');
                var t = sec.querySelector('.form-card-toggle');
                if (t) { t.setAttribute('aria-expanded', 'false'); }
            }
        });
    });
})();
</script>
<div id="widgets-live" class="visually-hidden" role="status" aria-live="polite"></div>
<?php osc_current_admin_theme_path('parts/media-picker.php'); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

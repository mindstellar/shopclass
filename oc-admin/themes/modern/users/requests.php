<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

osc_admin_page(array(
    'section' => __('Users'),
    'heading' => __('Manage users'),
    'title'   => __('Role requests'),
    'docs'    => 'use/listings-and-moderation/#roles',
    'help'    => __('Users who asked for a role. Approve to give it, or refuse with a reason they are shown.'),
    'actions' => array(
        array(
            'icon'  => 'bi-plus-circle-fill',
            'url'   => osc_admin_base_url(true) . '?page=users&action=create',
            'title' => __('Add'),
        ),
        array(
            'icon'  => 'bi-gear-fill',
            'url'   => osc_admin_base_url(true) . '?page=users&action=settings',
            'title' => __('Settings'),
        ),
    ),
));

$rows    = (array) __get('requestRows');
$labels  = (array) __get('roleLabels');
$filter  = (string) __get('roleFilter');
$base    = osc_admin_base_url(true) . '?page=users';
$editUrl = static fn (int $userId): string => $base . '&action=edit&id=' . $userId;

$tableRows = array();
foreach ($rows as $i => $req) {
    $who  = $req['name'] !== '' ? $req['name'] : $req['email'];
    $note = (string) $req['note'];
    $tableRows[] = array(
        'pick'  => array('html' => '<input type="checkbox" name="req[]" value="' . osc_esc_html($req['user_id'] . ':' . $req['role']) . '" aria-label="'
            . osc_esc_html(sprintf(__('Select %s'), $who)) . '"/>'),
        'user'  => array('class' => 'osc-user-cell', 'html' => '<strong><a href="' . osc_esc_html($editUrl($req['user_id'])) . '">' . osc_esc_html($who) . '</a></strong>'
            . '<small>' . osc_esc_html($req['email']) . '</small>'),
        'role'  => array('html' => '<span class="osc-role-badge is-asked">' . osc_esc_html($req['label']) . '</span>'),
        'note'  => array('html' => $note === ''
            ? '<span class="text-muted">' . osc_esc_html(__('No note')) . '</span>'
            : '<span class="osc-clamp-2" title="' . osc_esc_html($note) . '">' . osc_esc_html($note) . '</span>'),
        'date'  => array('html' => osc_admin_date($req['date'])),
        'act'   => array('class' => 'osc-row-btns-cell', 'html' => '<div class="osc-row-btns">'
            . '<button type="submit" class="btn btn-sm btn-submit" form="role-row-' . (int) $i . '">' . osc_esc_html(__('Approve')) . '</button>'
            . '<a class="btn btn-sm btn-dim" href="' . osc_esc_html($editUrl($req['user_id']) . '&refuse=' . rawurlencode($req['role'])) . '">' . osc_esc_html(__('Refuse')) . '</a>'
            . '</div>'),
    );
}
$empty = array('title' => __('Requests'), 'text' => __('No role requests wait. New ones show here and in Needs your review.'));
if ($tableRows === array() && !AdminThemes::getInstance()->supports('empty-headings')) {
    $tableRows[] = array('cells' => array(
        'pick' => array('colspan' => 6, 'html' => '<p class="help-box">' . osc_esc_html($empty['text']) . '</p>'),
    ), 'class' => 'osc-table-empty-row');
}
?>
<?php osc_current_admin_theme_path('parts/header.php'); ?>
    <?php osc_admin_body_open(array('class' => 'relative')); ?>
        <?php osc_admin_tab_nav(array(
            array('label' => __('All users'), 'url' => $base),
            array('label' => __('Requests'), 'url' => $base . '&requests=1', 'active' => true, 'count' => (int) __get('requestCount')),
        )); ?>
        <?php osc_admin_list_filter(array(
            'page'   => 'users',
            'id'     => 'role-request-filter',
            'hidden' => array('requests' => '1'),
            'fields' => array(array(
                'type'        => 'select',
                'name'        => 'role',
                'id'          => 'rRole',
                'label'       => __('Role'),
                'placeholder' => __('Any role'),
                'options'     => $labels,
                'value'       => $filter,
            )),
            'bulk'   => array(
                'options' => array(array('value' => 'role_approve_bulk', 'data-dialog-content' => '', 'label' => osc_esc_html(__('Approve')))),
                'form'    => 'datatablesForm',
            ),
        )); ?>
        <form id="datatablesForm" action="<?php echo osc_esc_html(osc_admin_base_url(true)); ?>" method="post">
            <input type="hidden" name="page" value="users"/>
            <input type="hidden" name="return" value="requests"/>
            <input type="hidden" name="return_role" value="<?php echo osc_esc_html($filter); ?>"/>
            <?php osc_admin_table(array(
                'pick' => array('label_html' => '<input type="checkbox" id="check_all" aria-label="' . osc_esc_html(__('Select all')) . '"/>', 'class' => 'col-bulkactions', 'col_name' => false),
                'user' => array('label' => __('User'), 'class' => 'col-email', 'col_name' => false),
                'role' => array('label' => __('Asks for'), 'class' => 'col-role', 'col_name' => false),
                'note' => array('label' => __('Note'), 'class' => 'col-note'),
                'date' => array('label' => __('Asked'), 'class' => 'col-date', 'sorted' => 'asc'),
                'act'  => array('label' => __('Answer'), 'hide_label' => true, 'class' => 'col-act', 'col_name' => false),
            ), $tableRows, array('wrap' => 'actions', 'id' => 'role-requests', 'stack' => true, 'empty' => $empty)); ?>
        </form>
        <?php foreach ($rows as $i => $req) { ?>
            <form id="role-row-<?php echo (int) $i; ?>" action="<?php echo osc_esc_html(osc_admin_base_url(true)); ?>" method="post">
                <input type="hidden" name="page" value="users"/>
                <input type="hidden" name="action" value="role_approve"/>
                <input type="hidden" name="user" value="<?php echo (int) $req['user_id']; ?>"/>
                <input type="hidden" name="role" value="<?php echo osc_esc_html($req['role']); ?>"/>
                <input type="hidden" name="return" value="requests"/>
                <input type="hidden" name="return_role" value="<?php echo osc_esc_html($filter); ?>"/>
            </form>
        <?php } ?>
    <?php osc_admin_body_close(); ?>
<?php osc_admin_pagination((array) __get('requestPaging')); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

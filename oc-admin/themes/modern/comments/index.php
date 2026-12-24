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

osc_admin_page(array(
    'section' => osc_mode_text(__('Listings'), __('Products')),
    'heading' => __('Comments'),
    'title'   => __('Comments'),
    'docs'    => 'use/listings-and-moderation/#comments',
    'help'    => __('Manage the comments that users publish on the listings on your site.'
                    . ' You can also edit, delete, activate or block comments.'),
    'actions' => array(
        array(
            'icon'  => 'bi-gear-fill',
            'url'   => osc_admin_base_url(true) . '?page=settings&amp;action=comments',
            'title' => __('Settings'),
        ),
    ),
));

$aData     = __get('aData');
$aRawRows  = __get('aRawRows');
$sort      = Params::getParam('sort');
$direction = Params::getParam('direction');

$columns = $aData['aColumns'];
$rows    = $aData['aRows'];

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array('class' => 'relative')); ?>
    <?php // "Hidden comments" was a lone button floating beside the table. It is a filter,
          // so it belongs in the filter bar with the search, not off on its own.?>
    <?php osc_admin_list_filter(array(
        'page'     => 'comments',
        'active'   => (bool) __get('withFilters'),
        'reset'    => osc_admin_base_url(true) . '?page=comments',
        'fields'   => array(
            array(
                'type'        => 'search',
                'name'        => 'sSearch',
                'id'          => 'fComment',
                'label'       => __('Search comments'),
                'placeholder' => __('Author, email or text'),
                'value'       => Params::getParam('sSearch'),
            ),
            array(
                'type'    => 'select',
                'name'    => 'showAll',
                'id'      => 'fShowAll',
                'label'   => __('Show'),
                'options' => array('' => __('All comments'), 'off' => __('Needs attention')),
                'value'   => Params::getParam('showAll') === 'off' ? 'off' : '',
            ),
        ),
        'bulk'     => array(
            'name'    => 'bulk_actions',
            'options' => __get('bulk_options'),
            'form'    => 'datatablesForm',
        ),
        'per_page' => array('label' => __('%d Comments'), 'current' => __get('iDisplayLength')),
    )); ?>
    <form class="" id="datatablesForm" action="<?php echo osc_admin_base_url(true); ?>" method="post"
          data-dialog-open="false">
        <input type="hidden" name="page" value="comments"/>
        <input type="hidden" name="action" value="bulk_actions"/>
        <?php
        $settingsUrl = AdminThemes::getInstance()->supports('empty-actions') && !osc_is_moderator()
            ? AdminMenu::getInstance()->get_array_menu()['settings']['sub']['settings_comments'][1] ?? null : null;
        osc_admin_data_table($aData, array(
            'fold' => array('into' => 'comment', 'columns' => array('author' => 1, 'date' => 2)),
            'sort'      => $sort,
            'direction' => $direction,
            'row_class' => static fn ($key, $row) => osc_apply_filter('datatable_comment_class', array(), $aRawRows[$key], $row),
            'empty'     => array(
                'title' => __('No comments to moderate'),
                'action' => $settingsUrl ? array('url' => $settingsUrl, 'label' => __('Comment settings')) : null,
                'text'  => __('Comments visitors leave on listings appear here for approval.'),
            ),
        ));
        ?>
    </form>
<?php osc_admin_body_close(); ?>
<?php
osc_admin_pagination($aData);
?>
<?php osc_admin_confirm_dialog(array(
    'id'      => 'deleteModal',
    'method'  => 'post',
    'fields'  => array('page' => 'comments', 'action' => 'delete', 'id' => ''),
    'title'   => __('Delete comment'),
    'text'    => __('This permanently deletes the comment from the listing. This cannot be undone.'),
    'confirm' => __('Delete'),
)); ?>
<?php osc_admin_bulk_confirm_dialog(); ?>
<script>
    function delete_dialog(id) {
        var deleteModal = document.getElementById('deleteModal');
        var input = deleteModal.querySelector('input[name="id[]"], input[name="id"]');
        if (input) { input.value = id; }
        deleteModal.showModal();
        return false;
    }
</script>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

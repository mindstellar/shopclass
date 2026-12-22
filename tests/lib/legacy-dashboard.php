<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The dashboard as it was drawn from the fixed view variables, kept so a test can compare the
 * widget-based dashboard with it. Include it after the view variables are set.
 */

$numItemsPerCategory = __get('numItemsPerCategory');
$numItems            = __get('numItems');
$numUsers            = __get('numUsers');
$numPendingComments  = (int) __get('numPendingComments');
$numReportedItems    = (int) __get('numReportedItems');
$aFeatured           = __get('aFeatured');
$toShip              = __get('toShip');
osc_admin_page(array(
    'section' => __('Dashboard'),
    'heading' => __('Dashboard'),
    'title'   => __('Dashboard'),
    'help'    => osc_mode_text(
        __('See your listings, your users and what needs your attention. Follow a link to act on it.'),
        __('See your products, your users and what needs your attention. Follow a link to act on it.')
    ),
));

osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(array('id' => 'dashboard')); ?>
    <?php
$attention = __get('attention');
if (is_array($attention) && $attention !== array()) {
?>
<section class="dash-attention" aria-labelledby="dashAttentionTitle">
    <h2 class="dash-attention-title" id="dashAttentionTitle"><?php _e('Needs attention'); ?></h2>
    <ul class="dash-attention-list">
        <?php foreach ($attention as $notice) {
            $href  = \mindstellar\admin\AdminNoticeView::href($notice);
            $label = $notice->title !== '' ? $notice->title : $notice->text; ?>
        <li class="dash-attention-row<?php echo $notice->level === 'critical' ? ' dash-attention-critical' : ''; ?>">
            <?php if ($href !== '') { ?>
            <a class="dash-attention-text" href="<?php echo osc_esc_html($href); ?>"><?php echo osc_esc_html($label); ?></a>
            <?php } else { ?>
            <span class="dash-attention-text"><?php echo osc_esc_html($label); ?></span>
            <?php } ?>
            <?php if ($notice->since > 0) { ?>
            <span class="dash-attention-age"><?php echo osc_esc_html(osc_admin_duration(time() - $notice->since)); ?></span>
            <?php } ?>
        </li>
        <?php } ?>
    </ul>
</section>
<?php } ?>

    <div class="dash-stats">
        <a class="dash-stat" href="<?php echo osc_admin_base_url(true); ?>?page=items">
            <span class="dash-stat-body">
                <span class="dash-stat-value"><?php echo number_format((int) $numItems); ?></span>
                <span class="dash-stat-label"><?php echo osc_mode_text(__('Listings'), __('Products')); ?></span>
            </span>
        </a>
        <a class="dash-stat" href="<?php echo osc_admin_base_url(true); ?>?page=users">
            <span class="dash-stat-body">
                <span class="dash-stat-value"><?php echo number_format((int) $numUsers); ?></span>
                <span class="dash-stat-label"><?php _e('Users'); ?></span>
            </span>
        </a>
        <a class="dash-stat<?php echo $numPendingComments > 0 ? ' dash-stat-flag' : ''; ?>" href="<?php echo osc_admin_base_url(true); ?>?page=comments">
            <span class="dash-stat-body">
                <span class="dash-stat-value"><?php echo number_format($numPendingComments); ?></span>
                <span class="dash-stat-label"><?php _e('Comments to moderate'); ?></span>
            </span>
        </a>
        <a class="dash-stat<?php echo $numReportedItems > 0 ? ' dash-stat-flag' : ''; ?>" href="<?php echo osc_admin_base_url(true); ?>?page=items&amp;action=items_reported&amp;sort=spam">
            <span class="dash-stat-body">
                <span class="dash-stat-value"><?php echo number_format($numReportedItems); ?></span>
                <span class="dash-stat-label"><?php echo osc_mode_text(__('Reported listings'), __('Reported products')); ?></span>
            </span>
        </a>
    </div>
    <?php if (is_array($toShip)) {
        $toShipUrl  = osc_admin_base_url(true) . '?page=billing&amp;toShip=1';
        $toShipOpts = array('id' => 'dash-to-ship', 'stack' => true);
        if ($toShip['count'] > 0) {
            $toShipOpts['count'] = (int) $toShip['count'];
        }
        osc_admin_panel_open(__('To ship'), $toShipOpts); ?>
                    <?php if ($toShip['orders'] === array()) { ?>
                        <?php osc_admin_empty(array('title' => __('Nothing to ship.'))); ?>
                    <?php } else { ?>
                        <ul class="dash-system">
                            <?php foreach ($toShip['orders'] as ['order' => $order, 'buyer' => $buyer]) { ?>
                                <li class="dash-system-row dash-ship-row">
                                    <a href="<?php echo osc_esc_html(osc_admin_billing_order_url($order->getId())); ?>"><?php echo osc_esc_html(\mindstellar\billing\Receipts::number($order)); ?></a>
                                    <span class="dash-system-label"><?php echo osc_esc_html($buyer); ?></span>
                                    <span class="dash-system-value"><?php echo osc_esc_html(osc_admin_money($order->getAmount(), $order->getCurrency())); ?></span>
                                    <span class="dash-ship-age"><?php echo osc_esc_html(osc_admin_duration(time() - (int) strtotime($order->getDate()))); ?></span>
                                </li>
                            <?php } ?>
                        </ul>
                        <a href="<?php echo $toShipUrl; ?>" class="btn btn-sm btn-dim"><?php _e('See all'); ?></a>
                    <?php } ?>
    <?php osc_admin_panel_close();
    } ?>
    <?php osc_admin_body_open(array('layout' => 'grid', 'class' => 'dash-cards')); ?>
        <?php osc_admin_panel_open(osc_mode_text(__('Listings by category'), __('Products by category')), array('class' => 'dash-category-card')); ?>
                    <?php
if (!empty($numItemsPerCategory)) {
    $categoryRow = static function (array $category, string $class = ''): array {
        $url = osc_admin_base_url(true) . '?page=items&amp;catId=' . (int)$category['pk_i_id'];

        return array(
            'name'  => array('html' => '<a href="' . $url . '">' . osc_esc_html($category['s_name']) . '</a>', 'class' => $class),
            'count' => $category['i_num_items'],
        );
    };
    $categoryRows = array();
    foreach ($numItemsPerCategory as $c) {
        $categoryRows[] = $categoryRow($c);
        foreach ($c['categories'] as $subc) {
            $categoryRows[] = $categoryRow($subc, 'children-cat');
        }
    }
    osc_admin_table(array(
        'name'  => __('Category'),
        'count' => array('label' => osc_mode_text(__('Listings'), __('Products')), 'numeric' => true),
    ), $categoryRows, array('wrap' => false));
    ?>
                    <?php } else { ?>
                        <?php echo osc_mode_text(__("There aren't any uploaded listing yet"), __('There are no products yet')); ?>
                    <?php } ?>
        <?php osc_admin_panel_close(); ?>
        <?php osc_admin_panel_open(__('Statistics'), array('class' => 'dash-stats-card')); ?>
                    <div id="widget-box-stats-listings" class="widget-box-stats">
                        <div id="placeholder-listing" class="graph-placeholder" height="120"></div>
                        <a href="<?php echo osc_admin_base_url(true); ?>?page=stats&amp;action=items" class="btn btn-sm btn-dim"><?php echo osc_mode_text(__('Listing statistics'), __('Product statistics')); ?></a>
                        <a href="<?php echo osc_admin_base_url(true); ?>?page=stats&amp;action=users" class="btn btn-sm btn-dim"><?php _e('User statistics'); ?></a>
                    </div>
        <?php osc_admin_panel_close(); ?>
        <?php osc_admin_panel_open(__('System status'), array('class' => 'dash-system-card')); ?>
                    <?php
                    $freeDisk = function_exists('disk_free_space') ? @disk_free_space(osc_uploads_path()) : false;
$rows = array(
    array(__('Shopclass version'), OSCLASS_VERSION),
    array(__('PHP version'), PHP_VERSION),
    array(__('Free disk space'), is_numeric($freeDisk) && $freeDisk > 0 ? \mindstellar\utility\Formatting::bytes((int) $freeDisk) : '—'),
    array(__('Max upload size'), ini_get('upload_max_filesize') ?: '—'),
    array(__('Memory limit'), ini_get('memory_limit') ?: '—'),
);
?>
                    <ul class="dash-system">
                        <?php foreach ($rows as $r) { ?>
                            <li class="dash-system-row">
                                <span class="dash-system-label"><?php echo osc_esc_html($r[0]); ?></span>
                                <span class="dash-system-value" dir="ltr"><?php echo osc_esc_html($r[1]); ?></span>
                            </li>
                        <?php } ?>
                    </ul>
        <?php osc_admin_panel_close(); ?>
    <?php osc_admin_body_close(); ?>
<?php osc_admin_body_close(); ?>

<?php osc_current_admin_theme_path('parts/footer.php'); ?>

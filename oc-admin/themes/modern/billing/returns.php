<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\billing\ReturnRequest;

$rows   = (array) __get('rows');
$titles = (array) __get('titles');
$worth  = (array) __get('worth');
$users  = (array) __get('users');
$counts = (array) __get('counts');
$show   = (string) __get('show');

$base    = osc_admin_base_url(true) . '?page=billing';
$filters = array(
    'open'      => __('Open returns'),
    'requested' => __('Waiting for you'),
    'accepted'  => __('Accepted'),
    'all'       => __('All returns'),
);

osc_admin_page(array(
    'section' => __('Billing'),
    'title'   => __('Returns'),
    'docs'    => 'use/shop/#returns',
    'help'    => __('Items shoppers ask to send back. Accept or refuse each one on its order, and refund it there once the goods are back.'),
    'heading' => __('Orders'),
));
?>
<?php osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(); ?>

    <?php osc_admin_tab_nav((array) __get('tabs')); ?>

    <?php osc_admin_toolbar_open(); ?>
        <?php osc_admin_list_filter(array(
            'page'   => 'billing',
            'hidden' => array('action' => 'returns'),
            'active' => $show !== 'open',
            'reset'  => $base . '&action=returns',
            'submit' => __('Filter'),
            'fields' => array(
                array(
                    'type'    => 'select',
                    'name'    => 'show',
                    'id'      => 'fReturns',
                    'label'   => __('Show'),
                    'options' => $filters,
                    'value'   => $show,
                ),
            ),
        )); ?>
        <p class="billing-summary">
            <?php printf(
                osc_esc_html(/* translators: each %s is a count of returns */ __('%1$s open · %2$s waiting for you · %3$s accepted')),
                '<strong>' . number_format((int) ($counts['open'] ?? 0)) . '</strong>',
                '<strong>' . number_format((int) ($counts['requested'] ?? 0)) . '</strong>',
                '<strong>' . number_format((int) ($counts['accepted'] ?? 0)) . '</strong>'
            ); ?>
        </p>
    <?php osc_admin_toolbar_close(); ?>

    <?php if ($rows === array()) {
        osc_admin_empty(array(
            'title' => $show === 'all' ? __('No returns yet') : __('No returns to show'),
            'text'  => $show === 'all' ? __('A return appears here when a shopper asks for one.') : __('Nothing is waiting here. Refused, withdrawn and refunded returns show under All returns.'),
        ));
    } else {
        $records = AdminThemes::getInstance()->supports('record-rows');
        $tableRows = array();
        foreach ($rows as $row) {
            $order  = $row['order'];
            $return = $row['return'];
            $user   = $users[$order->getUserId()] ?? null;
            $known  = array();
            foreach ((array) ($titles[$order->getId()] ?? array()) as $line) {
                $known[(int) $line['id']] = (string) $line['title'];
            }
            [$tone, $word] = array(ReturnRequest::adminBadge($return->state), ReturnRequest::adminLabel($return->state));
            $orderUrl      = $base . '&action=order&id=' . $order->getId();
            $number = '#' . $order->getId();
            $label = osc_esc_html(sprintf(__('Return %d'), $return->n));
            $tableRows[] = array(
                'status' => array('html' => \mindstellar\admin\ui\Form::statusBadge($tone, osc_esc_html($word))),
                'order'  => $records
                    ? ['record' => ['class' => 'billing-order-link', 'url' => $orderUrl, 'title' => $number, 'meta' => $label]]
                    : array('html' => '<a class="billing-order-link" href="' . osc_esc_html($orderUrl) . '"><strong>' . $number . '</strong></a>'
                        . '<br><span class="text-muted">' . $label . '</span>'),
                'buyer'  => array('render' => static function () use ($order, $user): void {
                    if ($order->isGuest()) {
                        echo osc_esc_html($order->buyerName() ?: $order->buyerEmail()); ?><br><span class="text-muted"><?php _e('Guest'); ?></span>
                    <?php } elseif ($user !== null) { ?>
                        <a href="<?php echo osc_esc_html(osc_admin_base_url(true) . '?page=users&action=edit&id=' . $order->getUserId()); ?>"><?php echo osc_esc_html(\mindstellar\user\UserStore::displayName($user)); ?></a>
                    <?php } else { ?>
                        <span class="text-muted"><?php _e('Deleted user'); ?></span>
                    <?php }
                }),
                'items'  => $return->summary($known),
                'reason' => $return->reasonLabel(),
                'refund' => isset($worth[$order->getId()]) ? osc_admin_money((int) $worth[$order->getId()], $order->getCurrency()) : '–',
                'asked'  => array('html' => osc_admin_date($return->askedAt(), true)),
            );
        }
        osc_admin_table(array(
            'status' => array('label' => __('Status'), 'class' => 'col-status', 'col_name' => false),
            'order'  => _x('Order', 'purchase order'),
            'buyer'  => __('Buyer'),
            'items'  => $records ? ['label' => __('Items'), 'class' => 'col-items'] : __('Items'),
            'reason' => __('Reason'),
            'refund' => array('label' => __('To refund'), 'numeric' => true),
            'asked'  => __('Asked'),
        ), $tableRows, array('class' => 'billing-orders returns-table', 'stack' => true));
        if ($show !== 'all') { ?>
            <p class="billing-summary"><?php _e('Refused, withdrawn and refunded returns show under All returns and on each order.'); ?></p>
        <?php }
    } ?>
<?php osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

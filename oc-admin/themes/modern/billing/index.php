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

use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;

$orders   = __get('orders');
$users    = __get('users');
$summary  = __get('summary');
$gateways = __get('gateways');
$filters  = __get('filters');
$total    = (int)__get('total');
$pageNum  = (int)__get('pageNum');
$perPage  = (int)__get('perPage');
$toShip   = (bool)__get('toShip');
$partly   = is_array(__get('partlyRefunded')) ? __get('partlyRefunded') : array();

$base = osc_admin_base_url(true) . '?page=billing';

// The words for each status live here rather than in the model, so they translate.
$statusWords = array(
    Order::STATUS_PENDING   => __('Pending'),
    Order::STATUS_PAID      => __('Paid'),
    Order::STATUS_PROCESSING => __('Processing'),
    Order::STATUS_SHIPPED   => __('Shipped'),
    Order::STATUS_DELIVERED => __('Delivered'),
    Order::STATUS_FAILED    => __('Failed'),
    Order::STATUS_REFUNDED  => __('Refunded'),
    Order::STATUS_CANCELLED => __('Cancelled'),
);

$isFiltered = $toShip
              || ($filters['status'] ?? '') !== ''
              || ($filters['gateway'] ?? '') !== ''
              || (int)($filters['user_id'] ?? 0) > 0
              || ($filters['q'] ?? '') !== '';

osc_admin_page(array(
    'section' => __('Billing'),
    'title'   => __('Billing'),
    'docs'    => osc_mode_text('use/currencies-and-paid-listings/#paid-listings', 'use/shop/#3-orders'),
    'help'    => __('Every payment taken on this site, whichever payment plugin handled it. '
                    . 'Open an order to see what it bought and to settle or refund it by hand.'),
    'heading' => __('Orders'),
    'buttons' => osc_is_shop_mode() ? array(array(
        'label' => $toShip ? __('All orders') : __('To ship'),
        'url'   => $toShip ? $base : $base . '&toShip=1',
        'icon'  => $toShip ? 'bi-list' : 'bi-box-seam',
    )) : array(),
));
?>
<?php osc_current_admin_theme_path('parts/header.php'); ?>
<?php osc_admin_body_open(); ?>

    <?php $tabs = (array) __get('tabs');
    if (count($tabs) > 1) {
        osc_admin_tab_nav($tabs);
    } ?>

    <?php osc_admin_toolbar_open(); ?>
        <?php osc_admin_list_filter(array(
            'page'   => 'billing',
            'active' => $isFiltered,
            'reset'  => $base,
            'submit' => __('Filter'),
            'fields' => array_values(array_filter(array(
                array(
                    'type'        => 'search',
                    'name'        => 'q',
                    'id'          => 'fSearch',
                    'label'       => __('Search'),
                    'placeholder' => __('Order number, name or email'),
                    'value'       => (string) ($filters['q'] ?? ''),
                ),
                array(
                    'type'        => 'select',
                    'name'        => 'status',
                    'id'          => 'fStatus',
                    'label'       => __('Status'),
                    'placeholder' => __('Any status'),
                    'options'     => $statusWords,
                    'value'       => (string) ($filters['status'] ?? ''),
                ),
                empty($gateways) ? null : array(
                    'type'        => 'select',
                    'name'        => 'gateway',
                    'id'          => 'fGateway',
                    'label'       => __('Payment method'),
                    'placeholder' => __('Any payment method'),
                    'options'     => array_combine($gateways, array_map('osc_billing_gateway_name', $gateways)),
                    'value'       => (string) ($filters['gateway'] ?? ''),
                ),
            ))),
        )); ?>

        <p class="billing-summary">
            <?php if (($filters['status'] ?? '') !== '') {
                printf(
                    osc_esc_html(_n('%s order', '%s orders', (int) $summary['count'])),
                    '<strong>' . number_format($summary['count']) . '</strong>'
                );
            } else {
                printf(
                    osc_esc_html(_n('%1$s order · %2$s paid · %3$s awaiting payment', '%1$s orders · %2$s paid · %3$s awaiting payment', (int) $summary['count'])),
                    '<strong>' . number_format($summary['count']) . '</strong>',
                    '<strong>' . number_format($summary['paid']) . '</strong>',
                    '<strong>' . number_format($summary['pending']) . '</strong>'
                );
            } ?>
        </p>
    <?php osc_admin_toolbar_close(); ?>

    <?php if (empty($orders)) {
        osc_admin_empty(array(
            'title' => $isFiltered ? __('No orders match this filter') : __('No orders yet'),
            'text'  => $isFiltered
                ? (($filters['q'] ?? '') !== '' ? __('Try a different search.') : __('Try a different status or payment method.'))
                : __('Orders appear here as soon as a payment plugin takes its first payment.'),
            'action' => $isFiltered
                ? array('label' => __('Clear filter'), 'url' => $base)
                : array(
                    'label' => __('Set up payments'),
                    'url'   => osc_admin_base_url(true) . '?page=settings&action=billing',
                ),
        ));
    } else { ?>
        <?php $showCredits = array_filter($orders, static fn ($o): bool => !$o->isGoods()) !== array(); ?>
        <?php
        $columns = array(
            'status'  => array('label' => __('Status'), 'class' => 'col-status', 'col_name' => false),
            'order'   => _x('Order', 'purchase order'),
            'user'    => __('User'),
            'gateway' => __('Payment method'),
            'amount'  => array('label' => __('Amount'), 'numeric' => true),
        );
        if ($showCredits) {
            $columns['credits'] = array('label' => __('Credits'), 'numeric' => true);
        }
        $columns['date'] = __('Date');

        $orderRows = AdminThemes::getInstance()->supports('record-rows');
        if ($orderRows) {
            $columns = [
                'order'   => $columns['order'],
                'user'    => ['label' => __('Buyer'), 'class' => 'col-buyer'],
                'gateway' => __('Payment'),
            ] + $columns;
        }
        $tableRows = array();
        foreach ($orders as $order) {
            $user     = $users[$order->getUserId()] ?? null;
            $orderUrl = $base . '&action=order&id=' . $order->getId();
            $held = $order->isListing() && $order->meta(OrderStore::PUBLISH_FAILED) !== null && OrderStore::listingState((int) $order->listingId()) === 'held';
            $cells    = array(
                'status' => array('render' => static function () use ($order, $statusWords, $partly): void {
                    osc_admin_status($order->shownStatus(), $statusWords[$order->shownStatus()] ?? $order->shownStatus());
                    if (isset($partly[$order->getId()])) { ?>
                        <br><span class="text-muted"><?php _e('Partly refunded'); ?></span>
                    <?php }
                }),
                'order' => array('render' => static function () use ($order, $orderUrl, $held): void { ?>
                    <a class="billing-order-link" href="<?php echo osc_esc_html($orderUrl); ?>">
                        <?php echo osc_esc_html('#' . $order->getId()); ?>
                    </a>
                    <?php if ($order->isGoods()) { ?>
                        <br><span class="text-muted"><?php echo osc_esc_html($order->getLabel()); ?></span>
                    <?php } elseif ($order->isListing()) { ?>
                        <br><span class="text-muted"><?php echo osc_esc_html($order->getLabel()); ?></span>
                        <?php if ($held) { ?>
                            <span class="text-muted">· <?php _e('listing not published'); ?></span>
                        <?php } ?>
                    <?php }
                }),
                'user' => array('render' => static function () use ($user, $order): void {
                    if ($order->isGuest()) { ?>
                        <?php echo osc_esc_html(__('Guest')); ?> <span class="text-muted"><?php echo osc_esc_html($order->buyerEmail()); ?></span>
                    <?php } elseif ($user !== null) { ?>
                        <a href="<?php echo osc_esc_html(
                            osc_admin_base_url(true) . '?page=users&action=edit&id=' . $order->getUserId()
                        ); ?>"><?php echo osc_esc_html(\mindstellar\user\UserStore::displayName($user)); ?></a>
                    <?php } else {
                        $buyer = (array) $order->meta('_buyer');
                        $kept  = trim((string) ($buyer['name'] ?? '')) ?: trim((string) ($buyer['email'] ?? ''));
                        ?>
                        <span class="text-muted"><?php echo osc_esc_html($kept !== '' ? $kept . ' ' . __('(deleted)') : __('Deleted user')); ?></span>
                    <?php }
                }),
                'gateway' => osc_billing_gateway_name($order->getGateway()),
                'amount'  => osc_admin_money($order->getAmount(), $order->getCurrency()),
                'date'    => array('html' => osc_admin_date($order->getDate(), true)),
            );
            if ($orderRows) {
                $cells['order'] = ['record' => [
                    'class' => 'billing-order-link', 'url' => $orderUrl, 'title' => '#' . $order->getId(),
                    'meta' => $order->isGoods() || $order->isListing() ? osc_esc_html($order->getLabel()) : '',
                    'after' => '<div class="osc-row-actions"><a class="osc-row-view' . AdminThemes::getInstance()->classFor('link') . '" href="' . osc_esc_html($orderUrl)
                        . '" aria-label="' . osc_esc_html(__('View')) . ' #' . $order->getId() . '">' . osc_esc_html(__('View')) . '</a></div>',
                ]];
                if ($held) {
                    $cells['order']['record']['after'] .= '<span class="text-muted">· ' . osc_esc_html(__('listing not published')) . '</span>';
                }
            }
            if ($orderRows && ($order->shownStatus() === Order::STATUS_PENDING || (!$order->isFree() && ($order->isPaid() || $order->awaitsCash())))) {
                $payment = $order->isPaid() ? __('Paid') : __('Waiting for payment');
                $cells['gateway'] = array('html' => '<strong>' . osc_esc_html($payment) . '</strong>'
                    . '<br><span class="text-muted">' . osc_esc_html($cells['gateway']) . '</span>');
            }
            if ($showCredits) {
                $cells['credits'] = $order->isGoods() ? '–' : number_format($order->getCredits());
            }
            $tableRows[] = $cells;
        }
        osc_admin_table($columns, $tableRows, array(
            'class' => 'billing-orders',
            'stack' => true,
            'fold' => array('into' => 'order', 'columns' => array('user' => 1, 'date' => 2)),
        ));
        ?>
    <?php } ?>

    <?php osc_admin_pager(array(
        'total'    => $total,
        'per_page' => $perPage,
        'page'     => $pageNum,
        'base_url' => $base,
        'params'   => array_filter(array(
            'status'  => $filters['status'] ?? '',
            'gateway' => $filters['gateway'] ?? '',
            'userId'  => $filters['user_id'] ?? 0,
            'q'       => $filters['q'] ?? '',
            'toShip'  => $toShip ? 1 : 0,
        )),
    )); ?>
<?php osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

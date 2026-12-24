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

use mindstellar\admin\ui\Form;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\Fulfilment;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStock;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnRequest;

/** @var \mindstellar\billing\Order $order */
$order   = __get('order');
$entries = __get('entries');
$typed   = is_array(__get('typed')) ? __get('typed') : array();
$errors  = is_array(__get('errors')) ? __get('errors') : array();
// The carrier, tracking number and link boxes, shared by the ship and edit-tracking forms.
$carriers = is_array(__get('carriers')) ? __get('carriers') : array();
$trackingFields = static function (string $prefix, array $values, bool $showError = true) use ($errors, $carriers): void {
    echo '<div class="order-tracking-fields">';
    osc_admin_text(array(
        'id'    => $prefix . '-carrier',
        'name'  => 'carrier',
        'label' => __('Carrier'),
        'value' => (string) ($values['carrier'] ?? ''),
        'attrs' => array('maxlength' => 100) + ($carriers === array() ? array() : array('list' => 'order-carriers', 'autocomplete' => 'off')),
    ));
    if ($carriers !== array()) {
        echo '<div class="order-carrier-chips" role="group" aria-label="' . osc_esc_html(__('Common carriers')) . '">';
        foreach ($carriers as $carrierName) {
            echo '<button type="button" class="order-carrier-chip" data-osc-fill="#' . osc_esc_html($prefix) . '-carrier" data-osc-fill-value="'
                . osc_esc_html((string) $carrierName) . '">' . osc_esc_html((string) $carrierName) . '</button>';
        }
        echo '</div>';
    }
    osc_admin_text(array(
        'id'    => $prefix . '-number',
        'name'  => 'tracking',
        'label' => __('Tracking number'),
        'value' => (string) ($values['tracking'] ?? ''),
        'attrs' => array('maxlength' => 100),
    ));
    osc_admin_text(array(
        'id'    => $prefix . '-url',
        'name'  => 'trackingUrl',
        'label' => __('Tracking link'),
        'value' => (string) ($values['trackingUrl'] ?? ''),
        'error' => $showError ? ($errors['trackingUrl'] ?? '') : '',
        'attrs' => array('maxlength' => 500, 'placeholder' => 'https://'),
        'help'  => __('Optional. Must start with https://'),
    ));
    echo '</div>';
};
$actors  = is_array(__get('actors')) ? __get('actors') : array();
$actorWord = static function (array $row) use ($actors): string {
    $id = (int) ($row['id'] ?? 0);
    switch ($row['by'] ?? '') {
        case 'admin':
            return $actors['admin:' . $id] ?? sprintf(__('Admin #%d'), $id);
        case 'buyer':
            return __('The buyer');
        default:
            return __('The system');
    }
};
$balance = (int)__get('balance');
$refundable = (bool)__get('refundable');
$dashboardUrl = (string) __get('dashboardUrl');
$isGoods    = $order->isGoods();
$canCancel  = $order->isPending() || ($isGoods && $order->awaitsCash() && !($order->getStatus() === Order::STATUS_PROCESSING && $order->shipments() !== array()));
$lines      = is_array(__get('lines')) ? __get('lines') : array();
$fulfil     = $order->fulfilment() ?? array();
$address    = is_array($fulfil['address'] ?? null) ? $fulfil['address'] : array();
$buyer      = is_array($order->meta('_buyer')) ? $order->meta('_buyer') : array();
$short      = OrderStock::short($order);
$shipments  = $order->shipments();
$history    = $order->history();
$shippedQty = $order->shippedQty();
$lineTaxes  = array();
$codeLabel  = \mindstellar\billing\Invoices::codeLabel($order);
foreach ($lines as $l) {
    $lt = \mindstellar\billing\OrderLineStore::lineTax($l);
    if ($lt !== null) {
        $lineTaxes[(int) $l['id']] = \mindstellar\billing\LineTaxView::describe($lt, $order->getCurrency());
    }
}
$buyerFields = array_map(static fn (array $f): string => $f['label'] . ': ' . $f['value'], \mindstellar\billing\event\CheckoutFields::answers($order));
$itemLines  = array_values(array_filter($lines, static fn (array $l): bool => $l['kind'] === 'item'));
$lineTitles = array();
foreach ($itemLines as $l) {
    $lineTitles[(int) $l['id']] = (string) $l['title'];
}
$trackUrl   = Receipts::httpsUrl((string) ($fulfil['tracking_url'] ?? ''));
$documents  = is_array(__get('documents')) ? __get('documents') : array();
$refundLeft = (int) __get('refundLeft');
$refundRows = is_array(__get('refundRows')) ? __get('refundRows') : array();
$partly     = (bool) __get('partlyRefunded');
$partGateway = is_object(__get('partGateway')) ? __get('partGateway') : null;
$canRefundPart = $order->isPaid() && $order->getStatus() !== Order::STATUS_REFUNDED && $refundLeft > 0 && $refundRows !== array();
$rv         = is_array(__get('returnView')) ? __get('returnView') : array();
$return     = ($rv['return'] ?? null) instanceof ReturnRequest ? $rv['return'] : null;
$returnDraft = is_array($rv['draft'] ?? null) ? $rv['draft'] : null;
$returnNote = ($rv['note'] ?? null) instanceof Document ? $rv['note'] : null;
$canRefundReturn = $return !== null && $return->state === ReturnRequest::ACCEPTED && $canRefundPart && $returnDraft !== null;
$refundSent = $order->isPaid() && $order->meta(OrderStore::REFUND_REQUESTED) !== null;

// The view layer hands back '' for anything exported as null, so "absent" has to be
// tested for what it is rather than compared against null. Both of these are genuinely
// optional: the buyer's account may have been deleted, and the plugin that took the
// payment may have been uninstalled since.
$user    = is_array(__get('user')) ? __get('user') : null;
$gateway = is_object(__get('gateway')) ? __get('gateway') : null;
// Payment plugin off or not set up: the screen says so instead of hiding actions.
$gatewayLabel   = osc_billing_gateway_name($order->getGateway());
$gatewayWarning = '';
if ($gateway === null) {
    $gatewayWarning = sprintf(__('The %s payment plugin is not active.'), $gatewayLabel);
} elseif (!$gateway->isConfigured()) {
    $gatewayWarning = sprintf(__('The %s payment plugin is not set up.'), $gatewayLabel);
}
$pluginsUrl = osc_admin_base_url(true) . '?page=plugins';
$userName = $user !== null ? \mindstellar\user\UserStore::displayName($user) : ($order->isGuest() ? ($order->buyerName() ?: $order->buyerEmail()) : __('this user'));

$base       = osc_admin_base_url(true) . '?page=billing';
$actionUrl  = osc_admin_base_url(true);

$statusWords = array(
    Order::STATUS_PENDING   => __('Pending'),
    Order::STATUS_PAID      => __('Paid'),
    Order::STATUS_PROCESSING => __('Processing'),
    Order::STATUS_SHIPPED   => __('Shipped'),
    Order::STATUS_DELIVERED => __('Delivered'),
    Order::STATUS_FAILED    => __('Failed'),
    Order::STATUS_REFUNDED  => $order->isFree() ? __('Cancelled') : __('Refunded'),
    Order::STATUS_CANCELLED => __('Cancelled'),
);
$statusWord = $statusWords[$order->getStatus()] ?? $order->getStatus();

$reasonWords = array(
    'purchase' => __('Purchase'),
    'spend'    => __('Spent'),
    'refund'   => __('Refund'),
    'grant'    => __('Added by admin'),
    'revoke'   => __('Removed by admin'),
);

$rows = array(
    array(
        'label' => __('Status'),
        'value' => Form::statusBadge($order->shownStatus(), osc_esc_html($statusWord))
                   . ($partly ? ' ' . Form::statusBadge('refunded', osc_esc_html(__('Partly refunded'))) : ''),
        'html'  => true,
    ),
    array('label' => __('Amount'), 'value' => osc_admin_money($order->getAmount(), $order->getCurrency())),
);
if ($isGoods) {
    $rows[] = array('label' => _x('Order', 'purchase order'), 'value' => $order->getLabel());
} else {
    $rows[] = array('label' => __('Credits'), 'value' => number_format($order->getCredits()));
}

$listingId = $order->listingId();
if ($listingId !== null) {
    $rows[] = array(
        'label' => __('Listing'),
        'value' => OrderStore::listingState($listingId) === 'gone'
            ? osc_esc_html($order->getLabel()) . ' <span class="text-muted">' . osc_esc_html(__('(deleted)')) . '</span>'
            : '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=items&action=item_edit&id=' . $listingId) . '">'
              . osc_esc_html($order->getLabel()) . '</a>',
        'html'  => true,
    );
}

if ($order->isGuest()) {
    $rows[] = array(
        'label' => __('User'),
        'value' => osc_esc_html(__('Guest')) . ' <span class="text-muted">' . osc_esc_html($order->buyerEmail()) . '</span>',
        'html'  => true,
    );
} elseif ($user !== null) {
    $rows[] = array(
        'label' => __('User'),
        'value' => '<a href="' . osc_esc_html($base . '&action=wallet&userId=' . $order->getUserId()) . '">'
                   . osc_esc_html($userName) . '</a>'
                   . ' <span class="text-muted">' . osc_esc_html($user['s_email']) . '</span>',
        'html'  => true,
    );
    if (!$isGoods) {
        $rows[] = array('label' => __('Balance now'), 'value' => number_format($balance) . ' ' . __('credits'));
    }
} else {
    $rows[] = array('label' => __('User'), 'value' => __('This account has been deleted'));
}

$rows[] = array(
    'label' => __('Payment method'),
    'value' => $gateway !== null || $order->isFree()
        ? $gatewayLabel
        // The plugin that took this payment is not active. The order still has to
        // be readable and reconcilable, so the stored id stands in for the missing name.
        : sprintf(__('%s (plugin not active)'), $order->getGateway()),
);
if (!$order->isFree()) {
    $rows[] = array(
        'label' => __('Reference'),
        'value' => $order->getExternalRef() ?: __('None yet'),
        'mono'  => (bool)$order->getExternalRef(),
    );
}
if (Receipts::available($order)) {
    $receiptSent = $order->meta(OrderStore::RECEIPT_SENT);
    $rows[] = array(
        'label' => __('Receipt'),
        'value' => '<a href="' . osc_esc_html($base . '&action=receipt&id=' . $order->getId()) . '" target="_blank" rel="noopener">'
                   . osc_esc_html(__('View receipt')) . '</a>'
                   . ($receiptSent !== null
                       ? ' <span class="text-muted">' . osc_esc_html(__('emailed')) . ' '
                         . osc_admin_date((string) $receiptSent, true) . '</span>'
                       : ''),
        'html'  => true,
    );
}
if ($dashboardUrl !== '') {
    $rows[] = array(
        'label' => __('Provider'),
        'value' => '<a href="' . osc_esc_html($dashboardUrl) . '" target="_blank" rel="noopener noreferrer">'
                   . osc_esc_html(__('View payment'))
                   . ' <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>',
        'html'  => true,
    );
}
foreach ((array) __get('details') as $detail) {
    $rows[] = array('label' => $detail['label'], 'value' => $detail['value']);
}
if ($isGoods && ($fulfil['label'] ?? '') !== '') {
    $rows[] = array('label' => __('Delivery'), 'value' => (string) $fulfil['label']);
}
if ($isGoods && ($fulfil['shipped_at'] ?? null) !== null) {
    $rows[] = array('label' => __('Shipped'), 'value' => osc_admin_date((string) $fulfil['shipped_at'], true), 'html' => true);
    $carrier = trim((string) ($fulfil['carrier'] ?? '') . ' ' . (string) ($fulfil['tracking'] ?? ''));
    if ($carrier !== '' || $trackUrl !== '') {
        $rows[] = array(
            'label' => __('Tracking'),
            'value' => ($trackUrl !== ''
                ? '<a href="' . osc_esc_html($trackUrl) . '" target="_blank" rel="noopener noreferrer">'
                  . osc_esc_html($carrier !== '' ? $carrier : __('Track parcel')) . '</a>'
                : osc_esc_html($carrier)),
            'html'  => true,
        );
    }
}
if ($isGoods && $order->packed() !== null) {
    $packed = $order->packed();
    $rows[] = array(
        'label' => __('Packed'),
        'value' => osc_admin_date((string) $packed['at'], true) . ' <span class="text-muted">' . osc_esc_html($actorWord($packed)) . '</span>',
        'html'  => true,
    );
}
if ($isGoods && ($fulfil['delivered_at'] ?? null) !== null) {
    $rows[] = array('label' => __('Delivered'), 'value' => osc_admin_date((string) $fulfil['delivered_at'], true), 'html' => true);
}
$rows[] = array('label' => __('Created'), 'value' => osc_admin_date($order->getDate(), true), 'html' => true);
if ($order->getPaidDate() !== null) {
    $rows[] = array('label' => __('Paid'), 'value' => osc_admin_date($order->getPaidDate(), true), 'html' => true);
}
// Keys starting with "_" belong to core, and keys starting with the gateway id and "_" are the plugin's own notes.
$gatewayPrefix = $order->getGateway() . '_';
foreach ($order->getMeta() as $key => $value) {
    if (is_scalar($value) && strpos((string) $key, '_') !== 0 && strpos((string) $key, $gatewayPrefix) !== 0) {
        $rows[] = array('label' => (string)$key, 'value' => (string)$value);
    }
}

// The return request panel: open returns first in the column, a closed one read-only after the summary.
$returnPanel = static function () use ($return, $returnDraft, $returnNote, $canRefundReturn, $rv, $order, $lines, $fulfil, $actorWord, $actionUrl): void {
    $id     = (int) $order->getId();
    $asked  = $return->step(ReturnRequest::REQUESTED);
    $askedOn = substr((string) ($asked['at'] ?? ''), 0, 10);
    $after   = isset($fulfil['delivered_at'], $asked['at']) ? (int) floor((strtotime((string) $asked['at']) - strtotime((string) $fulfil['delivered_at'])) / 86400) : -1;
    $hint    = $after >= 0
        ? sprintf(/* translators: %1$d: the return's number, %2$s: the date it was asked, %3$d: days from delivery to the ask */ _n('Return %1$d · asked %2$s, %3$d day after delivery', 'Return %1$d · asked %2$s, %3$d days after delivery', $after), $return->n, $askedOn, $after)
        : sprintf(/* translators: %1$d: the return's number, %2$s: the date it was asked */ __('Return %1$d · asked %2$s'), $return->n, $askedOn);
    [$tone, $word] = array(ReturnRequest::adminBadge($return->state), ReturnRequest::adminLabel($return->state));
    $step          = $return->state === ReturnRequest::REQUESTED ? null : $return->step($return->state);
    $byId          = array();
    foreach ($lines as $line) {
        $byId[(int) $line['id']] = $line;
    }
    $fields = static function (string $action) use ($id, $return): string {
        return '<input type="hidden" name="page" value="billing"/><input type="hidden" name="action" value="' . osc_esc_html($action)
            . '"/><input type="hidden" name="id" value="' . $id . '"/><input type="hidden" name="n" value="' . (int) $return->n . '"/>';
    };

    osc_admin_panel_open(__('Return request'), array('stack' => true, 'class' => $return->isOpen() ? 'billing-detail-next' : '', 'id' => 'order-return', 'hint' => $hint));

    $rows = array(array(
        'label' => __('Status'),
        'value' => Form::statusBadge($tone, osc_esc_html($word))
            . ($step !== null ? ' <span class="text-muted">' . osc_admin_date($step['at'], true) . ' · ' . osc_esc_html($actorWord($step)) . '</span>' : ''),
        'html'  => true,
    ), array('label' => __('Reason'), 'value' => $return->reasonLabel()));
    if ($return->note !== '') {
        $rows[] = array('label' => __('Buyer\'s note'), 'value' => '<p class="return-note">' . osc_esc_html($return->note) . '</p>', 'html' => true);
    }
    if ($return->answer !== '') {
        $rows[] = array('label' => __('Your answer'), 'value' => '<p class="return-note">' . osc_esc_html($return->answer) . '</p>', 'html' => true);
    }
    if ($returnNote !== null) {
        $rows[] = array(
            'label' => __('Credit note'),
            'value' => '<a href="' . osc_esc_html(DocumentPage::adminUrl($returnNote)) . '" target="_blank" rel="noopener">' . osc_esc_html($returnNote->number) . '</a> '
                . osc_esc_html(osc_admin_money($returnNote->total, $returnNote->currency)),
            'html'  => true,
        );
    }
    osc_admin_definition($rows);

    $tableRows = array();
    foreach ($return->lines as $lineId => $qty) {
        $line  = $byId[$lineId] ?? array('title' => '#' . $lineId, 'sku' => '', 'qty' => $qty, 'unit' => 0);
        $extra = array_filter(array(trim((string) ($line['sku'] ?? '')) !== '' ? sprintf(/* translators: %s: the item's stock code */ __('SKU %s'), $line['sku']) : ''));
        $tableRows[] = array(
            'item'   => array('html' => osc_esc_html((string) $line['title']) . ($extra !== array() ? '<div class="text-muted">' . osc_esc_html(implode(' · ', $extra)) . '</div>' : '')),
            'asked'  => sprintf(/* translators: %1$d: units the buyer asked to return, %2$d: units bought */ __('%1$d of %2$d'), $qty, (int) $line['qty']),
            'unit'   => osc_admin_money((int) $line['unit'], $order->getCurrency()),
            'amount' => osc_admin_money((int) $line['unit'] * $qty, $order->getCurrency()),
        );
    }
    osc_admin_table(array(
        'item'   => __('Item'),
        'asked'  => array('label' => __('Asked'), 'numeric' => true),
        'unit'   => array('label' => __('Unit'), 'numeric' => true),
        'amount' => array('label' => __('Amount'), 'numeric' => true),
    ), $tableRows, array('class' => 'return-lines', 'stack' => true));

    if ($return->state === ReturnRequest::ACCEPTED) {
        if ($returnDraft !== null) {
            echo '<dl class="return-money">';
            foreach ((array) $returnDraft['data']['lines'] as $line) {
                $kind = (string) ($line['kind'] ?? '');
                $text = match (true) {
                    $kind === 'item'          => sprintf(/* translators: %1$d: how many units, %2$s: the item's title */ __('%1$d × %2$s'), (int) $line['qty'], (string) $line['title']),
                    !empty($line['included']) => sprintf(__('%s (included)'), (string) $line['title']),
                    default                   => (string) $line['title'],
                };
                echo '<dt>' . osc_esc_html($text) . '</dt><dd>' . osc_esc_html(osc_admin_money((int) $line['amount'], $order->getCurrency())) . '</dd>';
            }
            if ((int) $rv['shipping'] > 0) {
                echo '<dt>' . osc_esc_html(__('Delivery, not refunded')) . '</dt><dd class="is-off">' . osc_esc_html(osc_admin_money((int) $rv['shipping'], $order->getCurrency())) . '</dd>';
            }
            echo '<dt class="is-total">' . osc_esc_html(__('To refund')) . '</dt><dd class="is-total">' . osc_esc_html(osc_admin_money((int) $returnDraft['amount'], $order->getCurrency())) . '</dd></dl>';
        }
        if (!empty($rv['failed'])) {
            echo '<p class="panel-subtitle">' . osc_esc_html(__('The refund preview is unavailable: the credit note could not be drawn. The error is in the PHP error log.')) . '</p>';
        } elseif ($canRefundReturn) {
            echo '<p class="panel-subtitle">' . osc_esc_html(__('Refund now, or when the goods are back. The amount can be changed in the next step.')) . '</p>';
        } else {
            echo '<p class="panel-subtitle">' . osc_esc_html(__('These units can no longer be refunded as asked. Refuse this return, or use Refund part.')) . '</p>';
        }
    } elseif ($return->state === ReturnRequest::REQUESTED) {
        echo '<p class="panel-subtitle">' . osc_esc_html(__('Accept to send the buyer your return note. You refund later, when you choose.')) . '</p>';
    }

    if ($return->isOpen()) {
        echo '<div class="return-actions">';
        if ($return->state === ReturnRequest::REQUESTED) {
            echo '<form method="post" action="' . osc_esc_html($actionUrl) . '">' . $fields('order_return_accept') . '<button type="submit" class="btn btn-submit">' . osc_esc_html(__('Accept')) . '</button></form>';
        } elseif ($canRefundReturn) {
            echo '<button type="button" class="btn btn-submit" data-osc-dialog-open="#order-return-refund-dialog">' . osc_esc_html(__('Refund…')) . '</button>';
        }
        echo '<button type="button" class="btn btn-dim" data-osc-toggle="#return-refuse-box" aria-expanded="false" aria-controls="return-refuse-box">' . osc_esc_html(__('Refuse…')) . '</button></div>';
        echo '<form class="return-refuse" id="return-refuse-box" method="post" action="' . osc_esc_html($actionUrl) . '" hidden>' . $fields('order_return_refuse')
            . '<label class="form-label osc-field-required" for="return-refuse-answer">' . osc_esc_html(__('Answer to the buyer')) . '</label>'
            . '<textarea id="return-refuse-answer" name="answer" class="form-control" maxlength="500" required></textarea>'
            . '<div class="help-box">' . osc_esc_html(__('Required. The buyer gets it by email and sees it on the order.')) . '</div>'
            . '<div class="return-actions"><button type="submit" class="btn btn-danger">' . osc_esc_html(__('Refuse return')) . '</button>'
            . '<button type="button" class="btn btn-dim" data-osc-toggle="#return-refuse-box">' . osc_esc_html(__('Cancel')) . '</button></div></form>';
    }
    osc_admin_panel_close();
};

osc_admin_page(array(
    'section' => __('Billing'),
    'title'   => __('Billing'),
    'heading' => sprintf(__('Order #%d'), $order->getId()),
    'buttons' => array(array('label' => __('Back to orders'), 'url' => $base, 'icon' => 'bi-arrow-left')),
));
?>
<?php osc_current_admin_theme_path('parts/header.php'); ?>

    <?php
    $goodsStages = AdminThemes::getInstance()->supports('order-stages') && $isGoods;
    $summary = static function () use ($rows): void {
        osc_admin_panel_open(_x('Order', 'purchase order'), array('class' => 'billing-detail-summary'));
        osc_admin_definition($rows);
        osc_admin_panel_close();
    };
    osc_admin_body_open(array('layout' => 'split', 'class' => 'billing-detail-grid'));
    ?>
        <?php if ($goodsStages && $order->needsShipping() && ($order->isPaid() || $order->awaitsCash())) {
            $steps = array(Order::STATUS_PROCESSING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED);
            $current = $order->getStatus();
            if ($order->isPaid() && (!$order->isFree() || $current === Order::STATUS_PAID)) {
                array_unshift($steps, Order::STATUS_PAID);
            }
            $currentIndex = array_search($current, $steps, true);
            ?>
            <div class="osc-order-progress">
                <div class="osc-order-payment">
                    <strong><?php echo osc_esc_html(osc_admin_money($order->getAmount(), $order->getCurrency())); ?></strong>
                    <?php echo osc_esc_html($gatewayLabel); ?>
                    <?php if ($order->awaitsCash()) {
                        osc_admin_status('waiting', __('Waiting for payment'));
                    } ?>
                    <?php if ($partly) {
                        osc_admin_status('refunded', __('Partly refunded'));
                    } ?>
                </div>
                <ol class="osc-order-stages" aria-label="<?php echo osc_esc_html(__('Fulfilment')); ?>">
                    <?php foreach ($steps as $index => $step) {
                        $tone = $currentIndex !== false && $index <= $currentIndex
                            ? ($current === $step && $step === Order::STATUS_PROCESSING ? 'progress' : 'live') : '';
                        ?>
                        <li<?php if ($current === $step) { ?> aria-current="step"<?php } ?>>
                            <?php if ($index > 0) { ?><span class="osc-stage-progress<?php echo AdminThemes::getInstance()->classFor('progress'); ?>" aria-hidden="true"><span></span></span><?php } ?>
                            <span class="osc-stage-status<?php echo AdminThemes::getInstance()->classFor('status'); ?>"<?php if ($tone !== '') { ?> data-tone="<?php echo $tone; ?>"<?php } ?>><?php echo osc_esc_html($statusWords[$step]); ?></span>
                        </li>
                    <?php } ?>
                </ol>
            </div>
        <?php } ?>
        <?php if ($return !== null && $return->isOpen()) {
            $returnPanel();
        } ?>
        <?php if (!$goodsStages) {
            $summary();
        } ?>
        <?php if ($return !== null && !$return->isOpen()) {
            $returnPanel();
        } ?>

        <?php
        $showDocuments = static function () use ($documents): void {
            if ($documents === array()) {
                return;
            }
            osc_admin_panel_open(__('Documents'));
            $documentRows = array();
            foreach ($documents as $doc) {
                $documentRows[] = array(
                    'number' => array('html' => osc_esc_html($doc->number)
                        . ($doc->isCreditNote() ? ' <span class="text-muted">· ' . osc_esc_html(__('Credit note')) . '</span>' : '')),
                    'date'   => array('html' => osc_admin_date($doc->date, true)),
                    'total'  => DocumentPage::sign($doc) . osc_admin_money($doc->total, $doc->currency),
                    'view'   => array('html' => '<a href="' . osc_esc_html(DocumentPage::adminUrl($doc)) . '" target="_blank" rel="noopener">' . osc_esc_html(__('View')) . '</a>'),
                );
            }
            osc_admin_table(array(
                'number' => __('Number'),
                'date'   => __('Date'),
                'total'  => array('label' => __('Total'), 'numeric' => true),
                'view'   => array('label' => __('View'), 'hide_label' => true, 'col_name' => false),
            ), $documentRows, array('class' => 'order-documents', 'stack' => true));
            osc_admin_panel_close();
        };
        if (!$goodsStages) {
            $showDocuments();
        } ?>

        <?php $publishFailed = $order->meta(OrderStore::PUBLISH_FAILED);
        if ($listingId !== null && is_array($publishFailed)) {
            $publishReason = ListingCheckout::failureReason((string) ($publishFailed['reason'] ?? ''));
            $publishAt     = (string) ($publishFailed['at'] ?? '');
            osc_admin_callout('warning', osc_esc_html(OrderStore::listingState($listingId) === 'live'
                ? sprintf(__('Paid, but the listing could not be published (%1$s, %2$s). It was published later.'), $publishReason, $publishAt)
                : sprintf(__('Paid, but the listing could not be published: %1$s (%2$s). The credits are in the buyer\'s wallet.'), $publishReason, $publishAt)), array('html' => true));
        } ?>

        <?php $fulfilment = Fulfilment::states($order);
        if ($fulfilment !== array()) {
            $stateWords = array(
                Fulfilment::WAITING => array('pending', __('Waiting')),
                Fulfilment::RETRY   => array('pending', __('Trying again')),
                Fulfilment::DONE    => array('paid', __('Done')),
                Fulfilment::FAILED  => array('failed', __('Failed')),
                Fulfilment::SKIPPED => array('cancelled', __('Skipped')),
                Fulfilment::UNDONE  => array('cancelled', __('Taken back')),
            );
            $undoWords = array(
                Fulfilment::WAITING => array('pending', __('Waiting to be taken back')),
                Fulfilment::RETRY   => array('pending', __('Trying again to take it back')),
                Fulfilment::FAILED  => array('failed', __('Not taken back')),
            ) + $stateWords;
            $stepRows = array();
            foreach ($fulfilment as $stepName => $stepState) {
                $state = (string) ($stepState['state'] ?? '');
                $words = !Fulfilment::isOwed($order) && Fulfilment::canUndo($order, (string) $stepName) ? $undoWords : $stateWords;
                $word  = $words[$state] ?? array('', $state);
                $retry = Fulfilment::canRetry($order, (string) $stepName);
                $stepRows[] = array(
                    'step'    => Fulfilment::label((string) $stepName),
                    'state'   => array('html' => Form::statusBadge($word[0], osc_esc_html($word[1]))),
                    'at'      => array('html' => osc_admin_date((string) ($stepState['at'] ?? ''), true)),
                    'actions' => array('render' => static function () use ($retry, $order, $stepName, $state): void {
                        if (!$retry) {
                            if ($state === Fulfilment::FAILED && !Fulfilment::isRegistered((string) $stepName)) {
                                _e('Switch the plugin on to try again.');
                            }
                            return;
                        }
                        osc_admin_form_open(array('page' => 'billing', 'action' => 'order_fulfil_retry', 'horizontal' => false, 'class' => 'd-inline', 'fields' => array('id' => $order->getId(), 'step' => (string) $stepName))); ?>
                            <button type="submit" class="btn btn-sm btn-secondary"><?php _e('Try again'); ?></button>
                        <?php osc_admin_form_close(null, array('horizontal' => false));
                    }),
                );
            }
            osc_admin_panel_open(__('Fulfilment'));
            osc_admin_table(array(
                'step'    => __('Step'),
                'state'   => __('State'),
                'at'      => __('Updated'),
                'actions' => array('label' => __('Actions'), 'hide_label' => true, 'col_name' => false),
            ), $stepRows, array('class' => 'order-fulfilment', 'stack' => true));
            osc_admin_panel_close();
        } ?>

        <?php if ($isGoods) { ?>
            <?php if ($short !== array()) {
                $shortWords = array();
                foreach ($lines as $line) {
                    if (isset($short[$line['id']])) {
                        $shortWords[] = sprintf(__('%1$s (%2$d short)'), $line['title'], (int) $short[$line['id']]);
                    }
                }
                osc_admin_callout('warning', '<div>' . Form::statusBadge('failed', osc_esc_html(__('Oversold')))
                    . ' ' . osc_esc_html(__('Stock ran out after this order was paid. Short:'))
                    . ' ' . osc_esc_html(implode(', ', $shortWords)) . '</div>', array('html' => true));
            } ?>
            <?php osc_admin_panel_open(__('Items')); ?>
                <?php
                $itemColumns = array(
                    'item' => __('Item'),
                    'sku'  => __('SKU'),
                    'qty'  => array('label' => __('Qty'), 'numeric' => true),
                    'unit' => array('label' => __('Unit'), 'numeric' => true),
                );
                if ($lineTaxes !== array()) {
                    $itemColumns['tax'] = array('label' => __('Tax'), 'numeric' => true);
                }
                $itemColumns['amount'] = array('label' => __('Amount'), 'numeric' => true);

                $itemRows = array();
                foreach ($lines as $line) {
                    $isItem  = $line['kind'] === 'item';
                    $options = array();
                    foreach ((array) $line['options'] as $name => $value) {
                        $options[] = $name . ': ' . $value;
                    }
                    $title    = osc_esc_html($line['title']);
                    $itemCell = $isItem && $line['item_id'] !== null
                        ? '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=items&action=item_edit&id=' . (int) $line['item_id']) . '">' . $title . '</a>'
                        : $title;
                    if ($options !== array()) {
                        $itemCell .= '<div class="text-muted">' . osc_esc_html(implode(', ', $options)) . '</div>';
                    }
                    if (($lineTaxes[(int) $line['id']]['code'] ?? '') !== '') {
                        $itemCell .= '<div class="text-muted">' . osc_esc_html($codeLabel . ' ' . $lineTaxes[(int) $line['id']]['code']) . '</div>';
                    }
                    $lt = $lineTaxes[(int) $line['id']] ?? null;
                    $itemRows[] = array(
                        'item'   => array('html' => $itemCell),
                        'sku'    => (string) $line['sku'],
                        'qty'    => $isItem ? (int) $line['qty'] : '',
                        'unit'   => $isItem ? osc_admin_money($line['unit'], $order->getCurrency()) : '',
                        'tax'    => $lt !== null ? $lt['rate_text'] . ' · ' . ($lt['included'] ? sprintf(__('%s incl.'), $lt['amount_text']) : $lt['amount_text']) : '',
                        'amount' => $line['kind'] === 'tax' && ($line['meta']['included'] ?? false) === true
                            ? sprintf(__('%s (included)'), osc_admin_money($line['unit'], $order->getCurrency()))
                            : osc_admin_money($line['amount'], $order->getCurrency()),
                    );
                }
                $itemRows[] = array(
                    'item'   => array('html' => osc_esc_html(__('Total')), 'th' => true, 'colspan' => count($itemColumns) - 1),
                    'amount' => array('html' => '<strong>' . osc_esc_html(osc_admin_money($order->getAmount(), $order->getCurrency())) . '</strong>'),
                );
                osc_admin_table($itemColumns, $itemRows);
                ?>
            <?php osc_admin_panel_close(); ?>

            <?php if ($goodsStages) {
                $showDocuments();
            } ?>
            <?php osc_admin_panel_open(__('Delivery address and buyer'), array('stack' => true)); ?>
                <p>
                    <?php echo implode('<br>', array_map('osc_esc_html', Receipts::addressLines($address))); ?>
                </p>
                <p class="panel-subtitle">
                    <?php $buyerName = trim((string) ($buyer['name'] ?? ''));
                    $buyerParts = array();
                    if ($buyerName !== '' && $buyerName !== trim((string) ($address['name'] ?? ''))) {
                        $buyerParts[] = osc_esc_html($buyerName);
                    }
                    if (($buyer['email'] ?? '') !== '') {
                        $buyerParts[] = '<a href="mailto:' . osc_esc_html(rawurlencode((string) $buyer['email'])) . '">' . osc_esc_html((string) $buyer['email']) . '</a>';
                    }
                    if (($buyer['phone'] ?? '') !== '') {
                        $buyerParts[] = osc_esc_html((string) $buyer['phone']);
                    }
                    echo implode(' · ', $buyerParts); ?>
                </p>
                <?php if ($buyerFields !== array()) { ?>
                    <p class="panel-subtitle"><?php echo implode('<br>', array_map('osc_esc_html', $buyerFields)); ?></p>
                <?php } ?>
            <?php osc_admin_panel_close(); ?>

            <?php if ($shipments !== array()) { ?>
                <?php osc_admin_panel_open(__('Shipments')); ?>
                    <?php
                    $parcelEdit = static function (int $n, array $shipment) use ($actionUrl, $order, $errors, $typed, $trackingFields): void { ?>
                        <details class="order-parcel-edit">
                            <summary><?php echo osc_esc_html(sprintf(__('Edit tracking of parcel %d'), $n)); ?></summary>
                            <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                                <input type="hidden" name="page" value="billing"/>
                                <input type="hidden" name="action" value="order_shipment_tracking"/>
                                <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                                <input type="hidden" name="n" value="<?php echo $n; ?>"/>
                                <?php $trackingFields('parcel' . $n, ($errors !== array() && (int) \Params::getParamInt('n') === $n ? $typed : array()) + array(
                                    'carrier'     => (string) ($shipment['carrier'] ?? ''),
                                    'tracking'    => (string) ($shipment['tracking'] ?? ''),
                                    'trackingUrl' => (string) ($shipment['url'] ?? ''),
                                ), $errors !== array() && (int) \Params::getParamInt('n') === $n); ?>
                                <button type="submit" class="btn btn-submit"><?php _e('Save tracking'); ?></button>
                            </form>
                        </details>
                    <?php };
                    $canEditParcels = in_array($order->getStatus(), array(Order::STATUS_PROCESSING, Order::STATUS_SHIPPED), true);
                    $shipmentRows   = array();
                    foreach ($shipments as $shipment) {
                        $n           = (int) ($shipment['n'] ?? 0);
                        $parcelUrl   = Receipts::httpsUrl((string) ($shipment['url'] ?? ''));
                        $carrierWord = trim((string) ($shipment['carrier'] ?? '') . ' ' . (string) ($shipment['tracking'] ?? ''));
                        $words       = array();
                        foreach ((array) ($shipment['lines'] ?? array()) as $sent) {
                            $words[] = (int) ($sent['qty'] ?? 0) . ' × ' . ($lineTitles[(int) ($sent['line'] ?? 0)] ?? __('Item'));
                        }
                        $shipmentRows[] = array(
                            'parcel'   => '#' . $n,
                            'items'    => implode(', ', $words),
                            'tracking' => array('html' => $parcelUrl !== ''
                                ? '<a href="' . osc_esc_html($parcelUrl) . '" target="_blank" rel="noopener noreferrer">' . osc_esc_html($carrierWord !== '' ? $carrierWord : __('Track parcel')) . '</a>'
                                : osc_esc_html($carrierWord)),
                            'sent'     => array('html' => osc_admin_date((string) ($shipment['at'] ?? ''), true)
                                . '<div class="text-muted">' . osc_esc_html($actorWord($shipment)) . '</div>'),
                        );
                        if ($canEditParcels) {
                            $shipmentRows[] = array(
                                'parcel' => array('colspan' => 4, 'render' => static fn () => $parcelEdit($n, $shipment)),
                            );
                        }
                    }
                    osc_admin_table(array(
                        'parcel'   => __('Parcel'),
                        'items'    => __('Items'),
                        'tracking' => __('Tracking'),
                        'sent'     => __('Sent'),
                    ), $shipmentRows);
                    ?>
                <?php osc_admin_panel_close(); ?>
            <?php } ?>

            <?php osc_admin_panel_open(__('History'), array('stack' => true)); ?>
                <?php
                // Credit notes are the refunds; a part refund moves no status, so it is only here.
                $events = array();
                foreach (array_reverse($history) as $entry) {
                    $events[] = array(
                        'at'   => (string) ($entry['at'] ?? ''),
                        'what' => sprintf(
                            __('%1$s to %2$s'),
                            $statusWords[$entry['from'] ?? ''] ?? (string) ($entry['from'] ?? ''),
                            $statusWords[$entry['to'] ?? ''] ?? (string) ($entry['to'] ?? '')
                        ),
                        'by'   => $actorWord($entry),
                    );
                }
                $returnNotes = array();
                foreach ($order->returns() as $ret) {
                    $note = null;
                    foreach ($documents as $doc) {
                        if ($ret->documentId !== null && $doc->id === $ret->documentId) {
                            $note = $doc;
                            $returnNotes[$doc->id] = true;
                        }
                    }
                    $refund = $note === null ? '' : osc_admin_money($note->total, $note->currency) . ' (' . $note->number . ')';
                    foreach ($ret->steps as $step) {
                        $events[] = array(
                            'at'   => $step['at'],
                            'what' => $ret->adminStep($step['state'], $lineTitles, $refund),
                            'by'   => $actorWord($step),
                        );
                    }
                }
                foreach ($documents as $doc) {
                    if ($doc->isCreditNote() && !isset($returnNotes[$doc->id])) {
                        $events[] = array(
                            'at'   => $doc->date,
                            'what' => sprintf(__('Refunded %1$s (%2$s)'), osc_admin_money($doc->total, $doc->currency), $doc->number),
                            'by'   => is_array($doc->data['refund']['actor'] ?? null) ? $actorWord($doc->data['refund']['actor']) : '',
                        );
                    }
                }
                usort($events, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
                ?>
                <?php if ($events === array()) { ?>
                    <p class="panel-subtitle"><?php echo osc_esc_html($order->isPending() ? __('Nothing has changed yet.') : __('No history kept before 7.1')); ?></p>
                <?php } else {
                    osc_admin_table(array(
                        'date'   => __('Date'),
                        'change' => __('Change'),
                        'by'     => __('By'),
                    ), array_map(static fn (array $event): array => array(
                        'date'   => array('html' => osc_admin_date($event['at'], true)),
                        'change' => $event['what'],
                        'by'     => $event['by'],
                    ), $events));
                } ?>
            <?php osc_admin_panel_close(); ?>
        <?php } else {
            // Only a credits order has a ledger: a goods order mints no credits.
            osc_admin_panel_open(__('Credit movements'));
            if (empty($entries)) {
                osc_admin_empty(array(
                    'title' => __('No credits moved yet'),
                    'text'  => __('Credits are added the moment this order is paid.'),
                ));
            } else {
                osc_admin_table(array(
                    'reason'  => __('What happened'),
                    'change'  => array('label' => __('Change'), 'numeric' => true),
                    'balance' => array('label' => __('Balance after'), 'numeric' => true),
                    'date'    => __('Date'),
                ), array_map(static function (array $entry) use ($reasonWords): array {
                    $amount = (int)$entry['i_amount'];

                    return array(
                        'reason'  => $reasonWords[$entry['s_reason']] ?? $entry['s_reason'],
                        'change'  => ($amount > 0 ? '+' : '') . number_format($amount),
                        'balance' => number_format((int)$entry['i_balance_after']),
                        'date'    => array('html' => osc_admin_date($entry['dt_date'], true)),
                    );
                }, $entries));
            }
            osc_admin_panel_close();
        } ?>
        <?php osc_admin_body_rail(); ?>
        <?php if ($carriers !== array()) {
            echo '<datalist id="order-carriers">';
            foreach ($carriers as $carrierName) {
                echo '<option value="' . osc_esc_html((string) $carrierName) . '"></option>';
            }
            echo '</datalist>';
        } ?>
        <?php if ($order->canProcess()) { ?>
            <?php osc_admin_panel_open(__('Processing'), array('class' => 'billing-detail-next')); ?>
                <p class="panel-subtitle"><?php _e('Start processing when you begin to pick and pack this order.'); ?></p>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_processing"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <button type="submit" class="btn btn-submit"><?php _e('Start processing'); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($order->canShip()) { ?>
            <?php osc_admin_panel_open($shipments === array() ? __('Ship this order') : __('Send another parcel'), array('class' => 'billing-detail-next')); ?>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>"
                      id="order-ship-form" data-osc-confirm-empty="#order-ship-dialog">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_shipment"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <?php if ($itemLines !== array()) {
                        osc_admin_table(array(
                            'item' => __('Item'),
                            'sent' => array('label' => __('Sent'), 'numeric' => true, 'td_class' => 'text-nowrap'),
                            'now'  => array('label' => __('Send now'), 'numeric' => true),
                        ), array_map(static function (array $line) use ($shippedQty): array {
                            $sentQty = (int) ($shippedQty[(int) $line['id']] ?? 0);
                            $open    = max(0, (int) $line['qty'] - $sentQty);

                            return array(
                                'item' => (string) $line['title'],
                                'sent' => sprintf(__('%1$d of %2$d'), $sentQty, (int) $line['qty']),
                                'now'  => array('render' => static function () use ($line, $open): void {
                                    echo '<input type="number" class="form-control" min="0" max="' . $open . '"'
                                        . ' name="qty[' . (int) $line['id'] . ']" value="' . $open . '"'
                                        . ' aria-label="' . osc_esc_html(sprintf(__('Quantity of %s to send now'), (string) $line['title'])) . '"'
                                        . ($open === 0 ? ' disabled' : '') . '/>';
                                }),
                            );
                        }, $itemLines));
                    } ?>
                    <?php $trackingFields('ship', $typed, (int) \Params::getParamInt('n') === 0); ?>
                    <button type="submit" class="btn btn-submit"><?php echo osc_esc_html($shipments === array() ? __('Mark shipped') : __('Send parcel')); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>

            <?php osc_admin_panel_open(__('Packed')); ?>
                <p class="panel-subtitle"><?php echo osc_esc_html($order->packed() !== null
                    ? __('This order is marked packed. The buyer gets no mail about it.')
                    : __('A label for staff while you pack. The buyer gets no mail, but the API shows when it was packed.')); ?></p>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_packed"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <input type="hidden" name="packed" value="<?php echo $order->packed() !== null ? 0 : 1; ?>"/>
                    <button type="submit" class="btn btn-dim"><?php echo osc_esc_html($order->packed() !== null ? __('Clear packed mark') : __('Mark packed')); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($isGoods && $order->getStatus() === Order::STATUS_SHIPPED) { ?>
            <?php osc_admin_panel_open(__('Delivery'), array('class' => 'billing-detail-next')); ?>
                <p class="panel-subtitle"><?php echo osc_esc_html($order->awaitsCash()
                    ? __('Mark this delivered once the courier has collected the cash. That also marks it paid.')
                    : __('Mark this delivered once the parcel has arrived.')); ?></p>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_delivered"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <button type="submit" class="btn btn-submit"><?php _e('Mark delivered'); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($isGoods && $order->getStatus() === Order::STATUS_SHIPPED && $shipments === array()) { ?>
            <?php osc_admin_panel_open(__('Edit tracking')); ?>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_tracking"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <?php $trackingFields('track', $typed + array(
                        'carrier'     => (string) ($fulfil['carrier'] ?? ''),
                        'tracking'    => (string) ($fulfil['tracking'] ?? ''),
                        'trackingUrl' => (string) ($fulfil['tracking_url'] ?? ''),
                    )); ?>
                    <button type="submit" class="btn btn-submit"><?php _e('Save tracking'); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($order->isPending()) { ?>
            <?php osc_admin_panel_open(__('Settle this order'), array('stack' => true)); ?>
                <p class="panel-subtitle">
                    <?php if ($isGoods) {
                        _e('Mark this paid when the money has arrived: a bank transfer, or cash on delivery.');
                    } else {
                        printf(
                            osc_esc_html(__('Marking this paid adds %s credits to the account straight away. '
                                            . 'Do it when the money has arrived but the payment method could not '
                                            . 'tell us — a bank transfer, or a callback that never came through.')),
                            number_format($order->getCredits())
                        );
                    } ?>
                </p>
                <?php if ($gatewayWarning !== '') {
                    osc_admin_callout('warning', '<div>' . osc_esc_html($gatewayWarning . ' ' . __('The payment may still come through '
                        . 'once it is back. Check the provider before you mark this paid by hand.'))
                        . ' <a href="' . osc_esc_html($pluginsUrl) . '">' . osc_esc_html(__('Open Plugins')) . '</a></div>', array('html' => true));
                } ?>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_paid"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <button type="submit" class="btn btn-submit"><?php _e('Mark as paid'); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($order->isGuest()) { ?>
            <?php osc_admin_panel_open(__('Order link')); ?>
                <p class="panel-subtitle"><?php _e('Sends the order email again to the guest, with a new link to the order. Earlier links keep working until they run out.'); ?></p>
                <form method="post" action="<?php echo osc_esc_html($actionUrl); ?>">
                    <input type="hidden" name="page" value="billing"/>
                    <input type="hidden" name="action" value="order_link"/>
                    <input type="hidden" name="id" value="<?php echo (int)$order->getId(); ?>"/>
                    <button type="submit" class="btn btn-dim"><?php _e('Email the order link'); ?></button>
                </form>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($canCancel) { ?>
            <?php osc_admin_panel_open(__('Cancel this order')); ?>
                <p class="panel-subtitle"><?php echo osc_esc_html($isGoods
                    ? __('Close an order that will not be paid. Stock held for it goes back on sale.')
                    : __('Close an order that will not be paid.')); ?></p>
                <button type="button" class="btn btn-dim" data-osc-dialog-open="#order-cancel-dialog"><?php _e('Cancel order'); ?></button>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($goodsStages) {
            $summary();
        } ?>
        <?php osc_admin_panel_open(__('About this order'), array('stack' => true, 'collapsible' => $goodsStages)); ?>
            <p class="panel-subtitle">
                <?php _e('An order records one attempt to pay. ShopClass stores what was bought and what '
                         . 'happened to it; the payment plugin handles the money itself and never gives '
                         . 'ShopClass the card details.'); ?>
            </p>
        <?php osc_admin_panel_close(); ?>

        <?php /* Last in the column, and the only red on the screen. A refund is the one
                 action here that takes something away, so it does not get to be the first
                 thing an admin's eye lands on. */ ?>
        <?php if ($canRefundPart) { ?>
            <?php osc_admin_panel_open(__('Refund part')); ?>
                <p class="panel-subtitle">
                    <?php echo osc_esc_html(sprintf(
                        __('Refund an amount or some of the units. A credit note is made. Up to %s is left to refund.'),
                        osc_admin_money($refundLeft, $order->getCurrency())
                    )); ?>
                </p>
                <button type="button" class="btn btn-dim"
                        data-osc-dialog-open="#order-refund-part-dialog"><?php _e('Refund part'); ?></button>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>

        <?php if ($order->isPaid() && $order->isFree()) { ?>
            <?php osc_admin_panel_open(__('Cancel this order')); ?>
                <p class="panel-subtitle"><?php _e('Nothing was charged, so no money goes back. Units not shipped go back on sale, and the buyer is told it was cancelled.'); ?></p>
                <button type="button" class="btn btn-danger" data-osc-dialog-open="#order-refund-dialog"><?php _e('Cancel order'); ?></button>
            <?php osc_admin_panel_close(); ?>
        <?php } elseif ($order->isPaid()) { ?>
            <?php osc_admin_panel_open(__('Refund'), array('stack' => true)); ?>
                <?php if ($refundable) { ?>
                    <p class="panel-subtitle">
                        <?php printf(
                            osc_esc_html($isGoods
                                ? __('Refund this payment through %s. The buyer gets the money back.')
                                : __('Refund this payment through %s. The buyer gets the money back '
                                     . 'and the credits are taken back.')),
                            osc_esc_html($gateway->getName())
                        ); ?>
                    </p>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-danger"
                                data-osc-dialog-open="#order-refund-gateway-dialog"><?php echo osc_esc_html(AdminThemes::getInstance()->supports('order-stages') ? __('Send refund') : __('Refund')); ?></button>
                        <button type="button" class="btn btn-dim"
                                data-osc-dialog-open="#order-refund-dialog"><?php _e('Record a refund'); ?></button>
                    </div>
                    <p class="panel-subtitle">
                        <?php _e('Already refunded at the provider? Record it instead, so nothing is sent twice.'); ?>
                    </p>
                <?php } else { ?>
                    <?php if ($gatewayWarning !== '') {
                        osc_admin_callout('warning', '<div>' . osc_esc_html($gatewayWarning . ' ' . __('This order cannot be refunded '
                            . 'from here. Turn the plugin on, or refund it in the provider\'s dashboard '
                            . 'and then use Record a refund.'))
                            . ' <a href="' . osc_esc_html($pluginsUrl) . '">' . osc_esc_html(__('Open Plugins')) . '</a></div>', array('html' => true));
                    } ?>
                    <?php if ($refundSent) { ?>
                        <p class="panel-subtitle">
                            <?php printf(
                                osc_esc_html(__('A refund was sent to the payment provider on %s, but it was not '
                                                . 'recorded here. Check the provider\'s dashboard, then record it.')),
                                osc_esc_html((string) $order->meta(OrderStore::REFUND_REQUESTED))
                            ); ?>
                        </p>
                    <?php } ?>
                    <p class="panel-subtitle">
                        <?php _e('Record a refund you have already made through your payment provider. '
                                 . 'ShopClass never asks the provider for the money back — it only writes down '
                                 . 'that you did.'); ?>
                    </p>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-danger"
                                data-osc-dialog-open="#order-refund-dialog"><?php _e('Record a refund'); ?></button>
                    </div>
                <?php } ?>
            <?php osc_admin_panel_close(); ?>
        <?php } ?>
    <?php osc_admin_body_close(); ?>

    <?php if ($refundable) {
        osc_admin_confirm_dialog(array(
            'id'      => 'order-refund-gateway-dialog',
            'url'     => $actionUrl,
            'fields'  => array(
                'page'   => 'billing',
                'action' => 'order_refund_gateway',
                'id'     => (int) $order->getId(),
            ),
            'title'   => sprintf(__('Refund order #%d?'), $order->getId()),
            'text'    => $isGoods
                ? sprintf(
                    __('%1$s sends %2$s back to %3$s. This cannot be undone.'),
                    $gateway->getName(),
                    osc_admin_money($order->getAmount(), $order->getCurrency()),
                    $userName
                )
                : sprintf(
                    __('%1$s sends %2$s back to the buyer, and %3$s credits are taken back from %4$s. '
                       . 'This cannot be undone.'),
                    $gateway->getName(),
                    osc_admin_money($order->getAmount(), $order->getCurrency()),
                    number_format($order->getCredits()),
                    $userName
                ),
            'confirm' => __('Refund'),
        ));
    }
    if ($canRefundPart) {
        // The fields of the part refund and of the return refund dialogs: $o sets what differs.
        $refundFields = static function (string $prefix, array $o) use ($order, $refundRows, $partGateway): string {
            ob_start(); ?>
        <div class="order-refund-part-fields">
            <?php osc_admin_text(array(
                'id'    => $prefix . '-amount',
                'name'  => 'amount',
                'label' => sprintf(__('Amount (%s)'), $order->getCurrency()),
                'value' => $o['amount'],
                'attrs' => array('inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => __('Empty: the chosen units')),
                'help'  => $o['amountHelp'],
            )); ?>
            <?php foreach ($refundRows as $row) {
                osc_admin_number(array(
                    'id'    => $prefix . '-qty-' . $row['id'],
                    'name'  => 'qty[' . $row['id'] . ']',
                    'label' => sprintf(__('%1$s, units (up to %2$d)'), $row['title'], $row['open']),
                    'value' => isset($o['qty'][$row['id']]) ? (string) $o['qty'][$row['id']] : '',
                    'attrs' => array('min' => 0, 'max' => $row['open'], 'step' => 1, 'placeholder' => '0') + ($o['clears'] ? array('data-osc-clears' => '#' . $prefix . '-amount') : array()),
                ));
            } ?>
            <?php osc_admin_text(array(
                'id'    => $prefix . '-reason',
                'name'  => 'reason',
                'label' => __('Reason'),
                'value' => $o['reason'],
                'attrs' => array('maxlength' => 200),
                'help'  => __('Printed on the credit note.'),
            )); ?>
            <?php osc_admin_checkbox(array(
                'id'      => $prefix . '-restock',
                'name'    => 'restock',
                'label'   => __('Put the units back in stock'),
                'checked' => $o['restock'],
                'help'    => $o['restockHelp'],
            )); ?>
            <?php if ($partGateway !== null) {
                osc_admin_checkbox(array(
                    'id'      => $prefix . '-via',
                    'name'    => 'via',
                    'label'   => sprintf(__('Send the money back through %s'), $partGateway->getName()),
                    'checked' => true,
                    'help'    => __('Off to only record a refund you have already made.'),
                ));
            } else { ?>
                <p class="panel-subtitle"><?php _e('Nothing is sent to the payment provider. Refund the money there, this records it.'); ?></p>
            <?php } ?>
        </div>
            <?php
            return (string) ob_get_clean();
        };
        osc_admin_confirm_dialog(array(
            'id'        => 'order-refund-part-dialog',
            'url'       => $actionUrl,
            'fields'    => array(
                'page'   => 'billing',
                'action' => 'order_refund_part',
                'id'     => (int) $order->getId(),
            ),
            'title'     => sprintf(__('Refund part of order #%d'), $order->getId()),
            'text'      => __('This cannot be undone.'),
            'body_html' => $refundFields('refund-part', array(
                'amount'      => '',
                'amountHelp'  => $lineTaxes !== array()
                    ? __('Leave empty to refund the chosen units with their own tax.')
                    : __('Leave empty to refund the chosen units with their share of tax.'),
                'qty'         => array(),
                'clears'      => false,
                'reason'      => '',
                'restock'     => $shippedQty === array(),
                'restockHelp' => __('Off for units that were shipped and are not coming back.'),
            )),
            'confirm'   => __('Refund part'),
        ));
        if ($canRefundReturn) {
            $returnQty = array();
            foreach ($refundRows as $row) {
                if (isset($return->lines[$row['id']])) {
                    $returnQty[$row['id']] = min($return->lines[$row['id']], $row['open']);
                }
            }
            $decimals = \mindstellar\currency\Money::decimals($order->getCurrency());
            osc_admin_confirm_dialog(array(
                'id'        => 'order-return-refund-dialog',
                'url'       => $actionUrl,
                'fields'    => array(
                    'page'   => 'billing',
                    'action' => 'order_return_refund',
                    'id'     => (int) $order->getId(),
                    'n'      => $return->n,
                ),
                'title'     => sprintf(__('Refund return %1$d of order #%2$d'), $return->n, $order->getId()),
                'text'      => __('This cannot be undone.'),
                'body_html' => $refundFields('return-refund', array(
                    'amount'      => number_format((int) $returnDraft['amount'] / \mindstellar\currency\Money::MICROS, $decimals, (string) (osc_locale_dec_point() ?: '.'), ''),
                    'amountHelp'  => __('The returned units with their tax. Delivery is not refunded. Change it if you need to; changing a unit count clears it.'),
                    'qty'         => $returnQty,
                    'clears'      => true,
                    'reason'      => sprintf(__('Return %1$d: %2$s'), $return->n, $return->reasonLabel()),
                    'restock'     => false,
                    'restockHelp' => __('Off for units that are damaged or not coming back.'),
                )),
                'confirm'   => __('Refund'),
            ));
        }
    }
    if ($canCancel) {
        osc_admin_confirm_dialog(array(
            'id'      => 'order-cancel-dialog',
            'url'     => $actionUrl,
            'fields'  => array(
                'page'   => 'billing',
                'action' => 'order_cancel',
                'id'     => (int) $order->getId(),
            ),
            'title'   => sprintf(__('Cancel order #%d?'), $order->getId()),
            'text'    => __('The buyer is not charged. This cannot be undone.'),
            'confirm' => __('Cancel order'),
        ));
    }
    if ($order->canShip()) {
        osc_admin_confirm_dialog(array(
            'id'           => 'order-ship-dialog',
            'tone'         => 'neutral',
            'confirm_form' => 'order-ship-form',
            'title'        => sprintf(__('Ship order #%d without a tracking number?'), $order->getId()),
            'text'         => __('The buyer will see the order as shipped with no carrier or tracking. You can add them later.'),
            'confirm'      => __('Mark shipped'),
        ));
    }
    if ($order->isPaid()) {
        osc_admin_confirm_dialog(array(
            'id'      => 'order-refund-dialog',
            'url'     => $actionUrl,
            'fields'  => array(
                'page'   => 'billing',
                'action' => 'order_refund',
                'id'     => (int) $order->getId(),
            ),
            'title'   => sprintf($order->isFree() ? __('Cancel order #%d?') : __('Record a refund for order #%d?'), $order->getId()),
            'text'    => $isGoods
                ? ($order->isFree()
                    ? __('Units not shipped go back on sale, and the buyer loses any downloads or access the order gave.')
                    : __('This records that the money was given back. Nothing is sent to the payment provider.'))
                : sprintf(
                    __('This takes %1$s credits back from %2$s. If they have already spent '
                       . 'them their balance will go below zero, and they will not be able to '
                       . 'spend again until it is back up.'),
                    number_format($order->getCredits()),
                    $userName
                ),
            'confirm' => $order->isFree() ? __('Cancel order') : __('Record the refund'),
        ));
    } ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>

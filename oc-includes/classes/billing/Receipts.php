<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\billing;

use mindstellar\billing\event\CheckoutFields;
use mindstellar\billing\event\ReceiptComposing;
use mindstellar\billing\event\ReturnDecided;
use mindstellar\billing\event\ReturnRequested;
use mindstellar\boot\CoreServices;
use mindstellar\currency\CurrencyService;
use mindstellar\location\LocationQuery;
use mindstellar\mail\CoreEmails;
use RuntimeException;
use Throwable;

/**
 * Payment receipts: the e-mail a buyer gets when an order is paid, and the printable page.
 *
 * A receipt is sent once per order. Billing::markPaid() calls sent() after the paid
 * transaction commits; if the mail cannot go out, a job on core's queue retries it. The
 * order's `_receipt_sent` meta key records that it went, so a replayed webhook, the queue
 * and an admin "mark paid" never send a second one.
 *
 * @package mindstellar\billing
 */
final class Receipts
{
    /** Job type that retries a receipt that could not be sent at once. */
    public const JOB = 'billing.receipt';

    /** Job type that retries a placed, shipped, delivered, cancelled, refunded or admin order mail that could not be sent at once. */
    public const MAIL_JOB = 'billing.order_mail';

    public const MAIL_PLACED  = 'placed';
    public const MAIL_SHIPPED = 'shipped';
    public const MAIL_ADMIN   = 'admin';
    public const MAIL_DELIVERED = 'delivered';
    public const MAIL_CANCELLED = 'cancelled';
    public const MAIL_REFUNDED  = 'refunded';

    /** Job kind of the mail for one parcel of an order that is not yet fully shipped. */
    public const MAIL_PART_SHIPPED = 'part_shipped';

    /** Job kind of the mail for one credit note that leaves part of an order's money unrefunded. */
    public const MAIL_PART_REFUNDED = 'part_refunded';

    /** Job kinds of the mails for a return: requested (to the shop), accepted and refused (to the buyer). */
    public const MAIL_RETURN_REQUESTED = 'return_requested';
    public const MAIL_RETURN_ACCEPTED  = 'return_accepted';
    public const MAIL_RETURN_REFUSED   = 'return_refused';

    /** Job kind of the mail with an invoice issued after the receipt went out. */
    public const MAIL_INVOICE = 'invoice';

    /** Order meta key holding when each return mail was sent, as `<n>:<kind>` => date. */
    private const RETURN_MAILS = '_mail_returns';

    /** Preference: e-mail a receipt when an order is paid. On unless switched off. */
    public const PREF_EMAIL = 'billing_receipt_email';

    /** Preference: free-text business details printed on every receipt. */
    public const PREF_BUSINESS = 'billing_receipt_business';

    /**
     * Sends the mail. Null uses osc_sendMail(); tests replace it.
     *
     * @var callable(array):bool|null
     */
    public static $mailer = null;

    /**
     * Whether receipts are e-mailed.
     *
     * @return bool
     */
    public static function emailEnabled(): bool
    {
        $value = osc_get_preference(self::PREF_EMAIL, Billing::PREF_GROUP);

        return $value === null || $value === '' ? true : (bool) $value;
    }

    /**
     * The business details an admin wrote for receipts, as plain text.
     *
     * @return string
     */
    public static function businessDetails(): string
    {
        return trim((string) osc_get_preference(self::PREF_BUSINESS, Billing::PREF_GROUP));
    }

    /**
     * The business details as HTML: escaped, line breaks kept.
     *
     * @return string
     */
    public static function businessHtml(): string
    {
        return nl2br(osc_esc_html(self::businessDetails()), false);
    }

    /**
     * Send the receipt for an order that was just paid, or queue it when that fails.
     * Never throws: a receipt must not break settlement.
     *
     * @param Order $order
     *
     * @return void
     */
    public static function afterPaid(Order $order): void
    {
        if (self::emailEnabled()) {
            self::sendOrQueueReceipt($order);
        }
        if ($order->isGoods()) {
            self::notify(self::MAIL_ADMIN, $order->getId());
        }
    }

    /**
     * Send the receipt now, or queue it when that fails.
     *
     * @param Order $order
     *
     * @return void
     */
    private static function sendOrQueueReceipt(Order $order): void
    {
        try {
            if (self::send($order->getId())) {
                return;
            }
        } catch (Throwable $e) {
            self::logFailure($order->getId(), $e);
        }

        try {
            osc_job_enqueue(
                self::JOB,
                array('order_id' => $order->getId()),
                array('unique_key' => 'order:' . $order->getId(), 'delay' => 60)
            );
        } catch (Throwable $e) {
            self::logFailure($order->getId(), $e);
        }
    }

    /**
     * `billing_order_placed`: a goods order that waits for its money (bank transfer, cash on
     * delivery) tells the buyer it was received and the admin that it came in.
     *
     * @param int $orderId
     * @param int $userId
     *
     * @return void
     */
    public static function afterPlaced($orderId, $userId = 0): void
    {
        $order = OrderStore::find((int) $orderId);
        if ($order === null || !$order->isGoods() || !in_array($order->getGateway(), Billing::HOLDS_STOCK, true)) {
            return;
        }
        self::notify(self::MAIL_PLACED, $order->getId());
        self::notify(self::MAIL_ADMIN, $order->getId());
    }

    /**
     * `billing_order_shipped`: tell the buyer the parcel is on its way.
     *
     * @param int $orderId
     * @param int $userId
     *
     * @return void
     */
    public static function afterShipped($orderId, $userId = 0): void
    {
        self::notify(self::MAIL_SHIPPED, (int) $orderId);
    }

    /**
     * `billing_shipment_add_after`: tell the buyer about a parcel that does not finish the order.
     * The parcel that does finish it is covered by `billing_order_shipped`.
     *
     * @param int $orderId
     * @param int $userId
     * @param int $n       The parcel's number on the order
     *
     * @return void
     */
    public static function afterShipmentAdded($orderId, $userId = 0, $n = 0): void
    {
        $orderId = (int) $orderId;
        $n       = (int) $n;
        try {
            if (self::sendPartShipped($orderId, $n)) {
                return;
            }
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }

        try {
            osc_job_enqueue(
                self::MAIL_JOB,
                array('order_id' => $orderId, 'kind' => self::MAIL_PART_SHIPPED, 'n' => $n),
                array('unique_key' => 'order:' . $orderId . ':shipment:' . $n, 'delay' => 60)
            );
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }
    }

    /**
     * Send the "part of your order has shipped" mail for one parcel, once per parcel.
     *
     * @param int $orderId
     * @param int $n       The parcel's number on the order
     *
     * @return bool true when the mail went, or there is nothing to send; false to try again
     */
    public static function sendPartShipped(int $orderId, int $n): bool
    {
        $order = OrderStore::find($orderId);
        if ($order === null || !$order->isGoods()) {
            return true;
        }
        $parcel = null;
        foreach ($order->shipments() as $shipment) {
            if ((int) ($shipment['n'] ?? 0) === $n) {
                $parcel = $shipment;
            }
        }
        if ($parcel === null || !empty($parcel['mailed']) || self::coversOrder($order, $n)) {
            return true;
        }
        // Claim the parcel under the row lock first, so a retry or a second sender finds it taken.
        if (!OrderStore::markShipmentMailed($orderId, $n)) {
            return true;
        }

        CoreEmails::resetOrderMailFailure();
        CoreEmails::orderPartShipped($order, $parcel);
        if (CoreEmails::orderMailFailed()) {
            OrderStore::markShipmentMailed($orderId, $n, false);

            return false;
        }

        return true;
    }

    /**
     * Whether parcels 1 to $n together carry every unit of every item line.
     *
     * @param Order $order
     * @param int   $n
     *
     * @return bool
     */
    private static function coversOrder(Order $order, int $n): bool
    {
        $sent = $order->shippedQty($n);
        foreach (OrderLineStore::itemLines($order->getId()) as $line) {
            if (($sent[$line['id']] ?? 0) < $line['qty']) {
                return false;
            }
        }

        return true;
    }

    /**
     * `billing_order_delivered`: tell the buyer the order arrived.
     *
     * @param int $orderId
     * @param int $userId
     *
     * @return void
     */
    public static function afterDelivered($orderId, $userId = 0): void
    {
        self::notify(self::MAIL_DELIVERED, (int) $orderId);
    }

    /**
     * `billing_order_cancelled`: tell the buyer the order was cancelled, whatever it was for.
     *
     * @param int $orderId
     * @param int $userId
     *
     * @return void
     */
    public static function afterCancelled($orderId, $userId = 0): void
    {
        self::notify(self::MAIL_CANCELLED, (int) $orderId);
    }

    /**
     * `billing_order_refunded`: tell the buyer the money is on its way back.
     *
     * @param int $orderId
     * @param int $userId
     * @param int $credits
     *
     * @return void
     */
    public static function afterRefunded($orderId, $userId = 0, $credits = 0): void
    {
        self::notify(self::MAIL_REFUNDED, (int) $orderId);
    }

    /**
     * `billing_document_issued`: tell the buyer about a credit note that does not close the order,
     * or an invoice issued after the receipt went out. The note that closes it is linked from the
     * refunded mail.
     *
     * @param int    $documentId
     * @param int    $orderId
     * @param string $type
     *
     * @return void
     */
    public static function afterDocumentIssued($documentId, $orderId = 0, $type = ''): void
    {
        if ($type !== Document::CREDIT_NOTE && $type !== Document::INVOICE) {
            return;
        }
        $documentId = (int) $documentId;
        $orderId    = (int) $orderId;
        $kind       = $type === Document::INVOICE ? self::MAIL_INVOICE : self::MAIL_PART_REFUNDED;
        try {
            if ($kind === self::MAIL_INVOICE ? self::sendLateInvoice($documentId) : self::sendPartRefunded($documentId)) {
                return;
            }
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }

        try {
            osc_job_enqueue(
                self::MAIL_JOB,
                array('order_id' => $orderId, 'kind' => $kind, 'doc' => $documentId),
                array('unique_key' => 'order:' . $orderId . ':doc:' . $documentId, 'delay' => 60)
            );
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }
    }

    /**
     * Send the invoice link when the invoice was issued after the receipt mail went out without it.
     *
     * @param int $documentId
     *
     * @return bool true when the mail went, or there is nothing to send; false to try again
     */
    public static function sendLateInvoice(int $documentId): bool
    {
        $document = DocumentStore::find($documentId);
        if ($document === null || $document->isCreditNote()) {
            return true;
        }
        $order = OrderStore::find($document->orderId);
        if ($order === null || $order->meta(OrderStore::RECEIPT_SENT) === null || $order->meta('_mail_' . self::MAIL_INVOICE) !== null) {
            return true;
        }
        $vars = self::vars($order);
        if ($vars['email'] === '') {
            return true;
        }
        $html = '<p>' . osc_esc_html(sprintf(__('The invoice for your order %1$s from %2$s is ready.'), $vars['label'], $vars['site'])) . '</p>'
                . '<p><a href="' . osc_esc_html(DocumentPage::url($document, $order)) . '">'
                . osc_esc_html(sprintf(__('View invoice %s'), $document->number)) . '</a></p>';
        $params = array(
            'from'      => _osc_from_email_aux(),
            'from_name' => osc_page_title(),
            'to'        => $vars['email'],
            'to_name'   => $vars['name'],
            'subject'   => sprintf(__('Invoice %1$s from %2$s'), $document->number, $vars['site']),
            'body'      => $html,
        );
        $sent = self::$mailer !== null ? (bool) (self::$mailer)($params) : (bool) osc_sendMail($params);
        if ($sent) {
            OrderStore::markMailSent($order->getId(), self::MAIL_INVOICE);
        }

        return $sent;
    }

    /**
     * Send the "part of your order was refunded" mail for one credit note, once per note.
     *
     * @param int $documentId
     *
     * @return bool true when the mail went, or there is nothing to send; false to try again
     */
    public static function sendPartRefunded(int $documentId): bool
    {
        $document = DocumentStore::find($documentId);
        if ($document === null || !$document->isCreditNote()) {
            return true;
        }
        $order = OrderStore::find($document->orderId);
        if ($order === null || !$order->isGoods() || $order->meta('_mail_doc:' . $documentId) !== null
            || DocumentStore::refundedTotal($order->getId()) >= $order->getAmount()) {
            return true;
        }

        CoreEmails::resetOrderMailFailure();
        CoreEmails::orderPartRefunded($order, $document);
        if (CoreEmails::orderMailFailed()) {
            return false;
        }
        OrderStore::markMailSent($order->getId(), 'doc:' . $documentId);

        return true;
    }

    /**
     * `ReturnRequested`: tell the shop a buyer asked to return items.
     */
    public static function onReturnRequested(ReturnRequested $event): void
    {
        self::notifyReturn(self::MAIL_RETURN_REQUESTED, $event->orderId(), $event->n());
    }

    /**
     * `ReturnDecided`: tell the buyer when the shop accepted or refused. Withdrawn and refunded
     * returns send nothing; a refund has its own mail.
     */
    public static function onReturnDecided(ReturnDecided $event): void
    {
        $kind = match ($event->state()) {
            ReturnRequest::ACCEPTED => self::MAIL_RETURN_ACCEPTED,
            ReturnRequest::REFUSED  => self::MAIL_RETURN_REFUSED,
            default                 => null,
        };
        if ($kind !== null) {
            self::notifyReturn($kind, $event->orderId(), $event->n());
        }
    }

    /**
     * Send one return mail, or queue it when that fails. Never throws.
     */
    private static function notifyReturn(string $kind, int $orderId, int $n): void
    {
        try {
            if (self::sendReturnMail($kind, $orderId, $n)) {
                return;
            }
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }

        try {
            osc_job_enqueue(
                self::MAIL_JOB,
                array('order_id' => $orderId, 'kind' => $kind, 'n' => $n),
                array('unique_key' => 'order:' . $orderId . ':return:' . $n . ':' . $kind, 'delay' => 60)
            );
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }
    }

    /**
     * Send one return mail, once per return and kind. The mail is claimed under the order's row
     * lock first, so a retry or a second sender finds it taken.
     *
     * @return bool true when the mail went, or there is nothing to send; false to try again
     */
    public static function sendReturnMail(string $kind, int $orderId, int $n): bool
    {
        $state = array(self::MAIL_RETURN_REQUESTED => ReturnRequest::REQUESTED, self::MAIL_RETURN_ACCEPTED => ReturnRequest::ACCEPTED, self::MAIL_RETURN_REFUSED => ReturnRequest::REFUSED)[$kind] ?? null;
        $order = $state === null ? null : OrderStore::find($orderId);
        if ($order === null || !$order->isGoods()) {
            return true;
        }
        $return = null;
        foreach ($order->returns() as $entry) {
            if ($entry->n === $n) {
                $return = $entry;
            }
        }
        if ($return === null || $return->step($state) === null) {
            return true;
        }
        $key     = $n . ':' . $kind;
        $claimed = false;
        OrderStore::withMeta($orderId, static function (array $meta) use ($key, &$claimed): array {
            $sent = is_array($meta[self::RETURN_MAILS] ?? null) ? $meta[self::RETURN_MAILS] : array();
            if (!isset($sent[$key])) {
                $sent[$key]              = date('Y-m-d H:i:s');
                $meta[self::RETURN_MAILS] = $sent;
                $claimed                 = true;
            }

            return $meta;
        });
        if (!$claimed) {
            return true;
        }

        CoreEmails::resetOrderMailFailure();
        CoreEmails::orderReturn($kind, $order, $return);
        if (!CoreEmails::orderMailFailed()) {
            return true;
        }
        OrderStore::withMeta($orderId, static function (array $meta) use ($key): array {
            unset($meta[self::RETURN_MAILS][$key]);
            if (($meta[self::RETURN_MAILS] ?? null) === array()) {
                unset($meta[self::RETURN_MAILS]);
            }

            return $meta;
        });

        return false;
    }

    /**
     * Send one order mail, or queue it when that fails. Never throws.
     *
     * @param string $kind One of the MAIL_* constants
     * @param int    $orderId
     *
     * @return void
     */
    public static function notify(string $kind, int $orderId): void
    {
        try {
            if (self::sendNotice($kind, $orderId)) {
                return;
            }
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }

        try {
            osc_job_enqueue(
                self::MAIL_JOB,
                array('order_id' => $orderId, 'kind' => $kind),
                array('unique_key' => 'order:' . $orderId . ':' . $kind, 'delay' => 60)
            );
        } catch (Throwable $e) {
            self::logFailure($orderId, $e);
        }
    }

    /**
     * Send one kind of order mail, once per order and kind. A failed send is flagged on CoreEmails::orderMailFailed().
     *
     * @param string $kind
     * @param int    $orderId
     *
     * @return bool true when the mail went, or there is nothing to send; false to try again
     */
    public static function sendNotice(string $kind, int $orderId): bool
    {
        $order = OrderStore::find($orderId);
        $mark  = '_mail_' . $kind;
        if (!in_array($kind, array(self::MAIL_PLACED, self::MAIL_SHIPPED, self::MAIL_ADMIN, self::MAIL_DELIVERED, self::MAIL_CANCELLED, self::MAIL_REFUNDED), true) || $order === null || (!$order->isGoods() && $kind !== self::MAIL_CANCELLED) || $order->meta($mark) !== null) {
            return true;
        }
        if (($kind === self::MAIL_SHIPPED && $order->getStatus() !== Order::STATUS_SHIPPED && $order->getStatus() !== Order::STATUS_DELIVERED)
            || ($kind === self::MAIL_PLACED && !$order->isPending() && !$order->isPaid())
            || ($kind === self::MAIL_DELIVERED && $order->getStatus() !== Order::STATUS_DELIVERED)
            || ($kind === self::MAIL_CANCELLED && $order->getStatus() !== Order::STATUS_CANCELLED)
            || ($kind === self::MAIL_REFUNDED && $order->getStatus() !== Order::STATUS_REFUNDED)
        ) {
            return true;
        }

        CoreEmails::resetOrderMailFailure();
        $send = array(
            self::MAIL_PLACED    => 'orderPlaced',
            self::MAIL_SHIPPED   => 'orderShipped',
            self::MAIL_DELIVERED => 'orderDelivered',
            self::MAIL_CANCELLED => 'orderCancelled',
            self::MAIL_REFUNDED  => 'orderRefunded',
            self::MAIL_ADMIN     => 'adminNewOrder',
        );
        CoreEmails::{$send[$kind]}($order);
        if (CoreEmails::orderMailFailed()) {
            return false;
        }
        OrderStore::markMailSent($orderId, $kind);

        return true;
    }

    /**
     * Send the receipt for an order, unless it went already.
     *
     * @param int $orderId
     *
     * @return bool true when the receipt is sent, or there is nothing to send (no such
     *              order, not paid, no buyer address); false when sending failed
     */
    public static function send(int $orderId): bool
    {
        $order = OrderStore::find($orderId);
        if ($order === null || !$order->isPaid() || $order->meta(OrderStore::RECEIPT_SENT) !== null) {
            return true;
        }

        $vars = self::vars($order);
        if ($vars['email'] === '') {
            return true;
        }
        $invoice = DocumentStore::invoiceOf($order->getId());
        if ($invoice !== null) {
            $vars['invoice_number'] = $invoice->number;
            $vars['invoice_url']    = DocumentPage::url($invoice, $order);
        }

        $params = array(
            'from'      => _osc_from_email_aux(),
            'from_name' => osc_page_title(),
            'to'        => $vars['email'],
            'to_name'   => $vars['name'],
            'subject'   => match (true) {
                $order->isFree()  => str_replace('{ORDER_NUMBER}', self::number($order), __('We received your order {ORDER_NUMBER}')),
                $order->isGoods() => sprintf(__('Your order %s is paid'), self::number($order)),
                default           => sprintf(__('Your receipt from %1$s, order #%2$d'), $vars['site'], $order->getId()),
            },
            'body'      => self::emailBody($vars),
        );

        $sent = self::$mailer !== null ? (bool) (self::$mailer)($params) : (bool) osc_sendMail($params);
        if ($sent) {
            OrderStore::markReceiptSent($orderId);
        }

        return $sent;
    }

    /**
     * Register the retry job's handler. A false send throws, so the queue tries again.
     *
     * @return void
     */
    public static function registerJobs(): void
    {
        osc_job_register_handler(self::JOB, static function ($job) {
            if (!self::send((int) $job->get('order_id'))) {
                throw new RuntimeException('receipt not sent');
            }
        }, array('priority' => 'urgent'));
        osc_job_describe(self::JOB, __('Payment receipt email'));
        osc_job_register_handler(self::MAIL_JOB, static function ($job) {
            $kind = (string) $job->get('kind');
            $sent = match ($kind) {
                self::MAIL_PART_SHIPPED  => self::sendPartShipped((int) $job->get('order_id'), (int) $job->get('n')),
                self::MAIL_PART_REFUNDED => self::sendPartRefunded((int) $job->get('doc')),
                self::MAIL_INVOICE       => self::sendLateInvoice((int) $job->get('doc')),
                self::MAIL_RETURN_REQUESTED, self::MAIL_RETURN_ACCEPTED, self::MAIL_RETURN_REFUSED => self::sendReturnMail($kind, (int) $job->get('order_id'), (int) $job->get('n')),
                default                  => self::sendNotice($kind, (int) $job->get('order_id')),
            };
            if (!$sent) {
                throw new RuntimeException('order e-mail not sent');
            }
        }, array('priority' => 'urgent'));
        osc_job_describe(self::MAIL_JOB, __('Order email'));
    }

    /**
     * Whether a receipt exists for the order: it was paid, and may since be refunded.
     *
     * @param Order $order
     *
     * @return bool
     */
    public static function available(Order $order): bool
    {
        return $order->isPaid() || $order->getStatus() === Order::STATUS_REFUNDED;
    }

    /**
     * Whether a visitor may see an order's receipt: an admin, or the buyer themself.
     *
     * @param Order $order
     * @param int   $userId  The signed-in user, 0 for none
     * @param bool  $isAdmin
     *
     * @return bool
     */
    public static function canView(Order $order, int $userId, bool $isAdmin): bool
    {
        return self::available($order) && OrderAccess::of($order, $userId, $isAdmin)->canView();
    }

    /**
     * The buyer's receipt page.
     *
     * @param int $orderId
     *
     * @return string
     */
    public static function url(int $orderId): string
    {
        return osc_core_url('billing_receipt', array('id' => $orderId));
    }

    /**
     * Print the receipt page for an order. The caller has checked who may see it.
     *
     * @param Order  $order
     * @param string $backUrl   Where the page's back link goes
     * @param string $backLabel Its text
     *
     * @return void
     */
    public static function render(Order $order, string $backUrl, string $backLabel): void
    {
        $receipt   = self::vars($order);
        $documents = DocumentStore::forOrder($order->getId());
        require ABS_PATH . 'oc-includes/osclass/gui/billing/receipt.php';
    }

    /**
     * Everything a receipt shows, as plain text. Escaping is the caller's.
     *
     * @param Order $order
     *
     * @return array<string,mixed>
     */
    public static function vars(Order $order): array
    {
        $paid = $order->getPaidDate() ?? $order->getDate();
        $name = $order->buyerName();
        $page = OrderLink::mailPage($order);

        return array(
            'site'     => osc_page_title(),
            'number'   => $order->getId(),
            'label'    => self::number($order),
            'date'     => osc_format_date($paid),
            'credits'  => $order->isGoods() ? $order->getLabel() : sprintf(__('%s credits'), number_format($order->getCredits())),
            'for'      => $order->isListing() ? $order->getLabel() : '',
            'amount'   => CurrencyService::make()->money($order->getAmount(), $order->getCurrency()),
            'method'   => osc_billing_gateway_name($order->getGateway()),
            'ref'      => (string) $order->getExternalRef(),
            'email'    => $order->buyerEmail(),
            'name'     => $name,
            'greet'    => $name,
            // A guest cannot open the receipt page, so its order page stands in.
            'url'      => $order->isGuest() ? $page : self::url($order->getId()),
            'order_url' => $page,
            'wallet'   => osc_billing_credits_enabled() ? osc_billing_wallet_url() : '',
            'business' => self::businessDetails(),
            'refunded' => $order->getStatus() === Order::STATUS_REFUNDED,
            'free'     => $order->isFree(),
            'to_ship'  => in_array($order->getStatus(), array(Order::STATUS_PAID, Order::STATUS_PROCESSING), true),
            'details'  => $order->isGoods() ? self::details($order) : null,
        ) + self::brand();
    }

    /**
     * The logo and accent colour the site's e-mails use, so the receipt matches them.
     *
     * @return array{logo:string,accent:string}
     */
    public static function brand(): array
    {
        $mail   = (array) osc_apply_filter('mail_layout_vars', array(
            'body'      => '',
            'subject'   => '',
            'preheader' => '',
            'site_name' => osc_page_title(),
            'site_url'  => osc_base_url(),
            'logo_url'  => '',
            'accent'    => '#0b7269',
            'footer'    => '',
        ), array());
        $logo   = (string) ($mail['logo_url'] ?? '');
        $accent = (string) ($mail['accent'] ?? '');

        return array(
            'logo'   => preg_match('~^(https?:)?//[^\s<>"\']+$~i', $logo) === 1 ? $logo : '',
            'accent' => preg_match('/^#[0-9a-f]{3,8}$/i', $accent) === 1 ? $accent : '#0b7269',
        );
    }

    /**
     * The order's number as the shop shows it, with the prefix it was placed with. An order
     * from before prefixes were kept takes today's prefix.
     *
     * @param Order $order
     *
     * @return string
     */
    public static function number(Order $order): string
    {
        $prefix = $order->meta(OrderStore::NUMBER_PREFIX);

        return osc_billing_order_number($order->getId(), is_string($prefix) ? $prefix : null);
    }

    /**
     * What a goods order holds, as plain text: every line, the address, how it goes and the
     * tracking once shipped, then the title, extra rows under the business details, summary rows
     * under the lines and footer that `ReceiptComposing` listeners (or old `billing_receipt_details`
     * callbacks) set. They change those four only. Escaping is the caller's.
     *
     * @param Order $order
     *
     * @return array{lines:array<int,array<string,mixed>>,address:string[],shipping:string,carrier:string,tracking:string,tracking_url:string,total:string,note:string,buyer_fields:list<array{label:string,value:string}>,title:string,extra:array<int,array{label:string,value:string}>,summary:array<int,array{label:string,value:string}>,footer:string}
     */
    public static function details(Order $order): array
    {
        $currency = $order->getCurrency();
        $money    = CurrencyService::make();
        $lines    = array();
        foreach (OrderLineStore::ofOrder($order->getId()) as $line) {
            $ship    = $line['kind'] === OrderLineStore::KIND_SHIPPING;
            $options = array();
            foreach ((array) ($line['options'] ?? array()) as $name => $value) {
                $options[] = $name . ': ' . $value;
            }
            $lineTax = OrderLineStore::lineTax($line);
            $lines[] = array(
                'tax'     => $lineTax === null ? null : LineTaxView::describe($lineTax, $currency),
                'kind'    => (string) $line['kind'],
                'title'   => (string) $line['title'],
                'options' => implode(', ', $options),
                'sku'     => (string) ($line['sku'] ?? ''),
                'qty'     => (string) $line['qty'],
                'unit'     => $money->money((int) $line['unit'], $currency, $ship, true),
                'amount'   => $money->money((int) $line['amount'], $currency, $ship, true),
                'included' => $line['kind'] === OrderLineStore::KIND_TAX && ($line['meta']['included'] ?? false) === true,
            );
        }
        $fulfilment = $order->fulfilment() ?? array();
        $address = self::addressLines((array) ($fulfilment['address'] ?? array()));
        $note    = $order->meta('_note');
        $details = array(
            'lines'        => $lines,
            'address'      => $address,
            'shipping'     => (string) ($fulfilment['label'] ?? ''),
            'carrier'      => (string) ($fulfilment['carrier'] ?? ''),
            'tracking'     => (string) ($fulfilment['tracking'] ?? ''),
            'tracking_url' => self::httpsUrl((string) ($fulfilment['tracking_url'] ?? '')),
            'total'        => $money->money($order->getAmount(), $currency, false, true),
            'note'         => is_string($note) ? $note : '',
            'buyer_fields' => self::buyerFields($order),
            'title'        => __('Receipt'),
            'extra'        => array(),
            'summary'      => array(),
            'footer'       => '',
        );
        $event = new ReceiptComposing($order, $details);
        CoreServices::dispatcher()->dispatch($event);

        return array(
            'title'   => $event->title(),
            'extra'   => $event->extraRows(),
            'summary' => $event->summaryRows(),
            'footer'  => $event->footer(),
        ) + $details;
    }

    /**
     * The buyer's checkout fields meant for the invoice, such as a tax number.
     *
     * @return list<array{label:string,value:string}>
     */
    public static function buyerFields(Order $order): array
    {
        return array_map(static fn (array $f): array => array('label' => $f['label'], 'value' => $f['value']), CheckoutFields::answers($order, true));
    }

    /**
     * A country's name for its two-letter code, or the code when the site does not know it.
     */
    /**
     * A delivery address as printed lines: name and phone, the lines in the country's own order,
     * then the country's name.
     *
     * @param array<string,mixed> $address ADDRESS keys
     *
     * @return list<string>
     */
    public static function addressLines(array $address): array
    {
        $raw = array_filter($address, 'is_string');

        return array_values(array_filter(array_merge(
            array(trim((string) ($raw['name'] ?? '')), trim((string) ($raw['phone'] ?? ''))),
            \mindstellar\user\AddressFormat::lines($raw),
            array(trim((string) ($raw['country'] ?? '')) === '' ? '' : self::countryName(trim((string) $raw['country'])))
        ), static fn (string $part): bool => $part !== ''));
    }

    private static function countryName(string $code): string
    {
        $name = (new LocationQuery())->lineage(strtoupper($code), 0, 0)['countryName'] ?? null;

        return is_string($name) && $name !== '' ? $name : $code;
    }

    /**
     * A string trimmed to $max characters with control characters made spaces (line breaks
     * kept when $lines), or '' for anything that is not a string.
     *
     * @param mixed $value
     */
    public static function plain($value, int $max, bool $lines = false): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = preg_replace($lines ? '/[\x00-\x09\x0B-\x1F\x7F]+/' : '/[\x00-\x1F\x7F]+/', ' ', str_replace("\r\n", "\n", $value)) ?? '';

        return mb_substr(trim($value), 0, $max, 'UTF-8');
    }

    /**
     * A web address a mail or page may link: https only, no spaces, no markup.
     *
     * @param string $url
     *
     * @return string the address, or '' when it is not one
     */
    public static function httpsUrl(string $url): string
    {
        $url = trim($url);

        return preg_match('~^https://[^\s<>"\']+$~i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
    }

    /**
     * The lines of a goods order as an HTML table. Every value is escaped here.
     *
     * @param array<string,mixed> $details From details()
     *
     * @return string
     */
    public static function linesHtml(array $details): string
    {
        $html = '<table cellpadding="6" cellspacing="0" border="0" style="width:100%">'
                . '<tr><th align="left">' . osc_esc_html(__('Item')) . '</th>'
                . '<th align="right">' . osc_esc_html(__('Qty')) . '</th>'
                . '<th align="right">' . osc_esc_html(__('Amount')) . '</th></tr>';
        foreach ($details['lines'] as $line) {
            $amount = !empty($line['included']) ? sprintf(__('%s (included)'), $line['unit']) : $line['amount'];
            $name   = $line['kind'] === OrderLineStore::KIND_ITEM
                ? '<strong>' . osc_esc_html($line['title']) . '</strong>'
                  . ($line['options'] !== '' ? '<br><span style="color:#666">' . osc_esc_html($line['options']) . '</span>' : '')
                  . ($line['sku'] !== '' ? '<br><span style="color:#666">' . osc_esc_html(sprintf(__('SKU %s'), $line['sku'])) . '</span>' : '')
                : osc_esc_html($line['title']);
            $html .= '<tr><td>' . $name . '</td>'
                     . '<td align="right">' . ($line['kind'] === OrderLineStore::KIND_ITEM ? osc_esc_html($line['qty']) : '') . '</td>'
                     . '<td align="right">' . osc_esc_html($amount) . '</td></tr>';
        }

        return $html . '<tr><td colspan="2"><strong>' . osc_esc_html(__('Total')) . '</strong></td>'
               . '<td align="right"><strong>' . osc_esc_html($details['total']) . '</strong></td></tr></table>';
    }

    /**
     * The delivery address as HTML, one line per part. Every value is escaped here.
     *
     * @param array<string,mixed> $details From details()
     *
     * @return string
     */
    public static function addressHtml(array $details): string
    {
        if ($details['address'] === array()) {
            return '';
        }
        $html = '<p><strong>' . osc_esc_html(__('Delivery address')) . '</strong><br>'
                . implode('<br>', array_map('osc_esc_html', $details['address'])) . '</p>';
        if ($details['shipping'] !== '') {
            $html .= '<p>' . osc_esc_html(sprintf(__('Delivery: %s'), $details['shipping'])) . '</p>';
        }

        return $html;
    }

    /**
     * The receipt e-mail's body. Every value is escaped here.
     *
     * @param array<string,mixed> $vars From vars()
     *
     * @return string
     */
    public static function emailBody(array $vars): string
    {
        if (!empty($vars['details'])) {
            return self::goodsEmailBody($vars);
        }
        $rows = array(
            __('Receipt number')  => $vars['label'],
            __('Date paid')       => $vars['date'],
            __('What you bought') => $vars['credits'],
            __('Amount paid')     => $vars['amount'],
            __('Payment method')  => $vars['method'],
        );
        if (($vars['for'] ?? '') !== '') {
            $rows[__('For')] = $vars['for'];
        }
        if ($vars['ref'] !== '') {
            $rows[__('Payment reference')] = $vars['ref'];
        }
        $rows[__('Paid by')] = $vars['email'];

        $html = self::greeting($vars)
                . '<p>' . osc_esc_html(sprintf(__('Thank you for your payment to %s.'), $vars['site'])) . '</p>'
                . '<table cellpadding="6" cellspacing="0" border="0">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="color:#666">' . osc_esc_html($label) . '</td>'
                     . '<td><strong>' . osc_esc_html((string) $value) . '</strong></td></tr>';
        }
        $html .= '</table>'
                 . '<p style="margin-top:24px"><a href="' . osc_esc_html($vars['url']) . '">'
                 . osc_esc_html(__('View or print your receipt')) . '</a></p>';
        if (($vars['invoice_url'] ?? '') !== '') {
            $html .= '<p><a href="' . osc_esc_html($vars['invoice_url']) . '">'
                     . osc_esc_html(sprintf(__('View invoice %s'), $vars['invoice_number'])) . '</a></p>';
        }
        if (($vars['wallet'] ?? '') !== '') {
            $html .= '<p><a href="' . osc_esc_html($vars['wallet']) . '">'
                     . osc_esc_html(__('Use your credits')) . '</a></p>';
        }
        if ($vars['business'] !== '') {
            $html .= '<p style="color:#666">' . nl2br(osc_esc_html($vars['business']), false) . '</p>';
        }

        return $html;
    }

    /**
     * "Hi <name>," as the other order mails open, with the e-mail address when there is no name.
     *
     * @param array<string,mixed> $vars From vars()
     *
     * @return string
     */
    private static function greeting(array $vars): string
    {
        $name = (string) (($vars['greet'] ?? '') ?: ($vars['email'] ?? ''));

        return $name === '' ? '' : '<p>' . osc_esc_html(sprintf(__('Hi %s,'), $name)) . '</p>';
    }

    /**
     * The order confirmation a buyer gets when a goods order is paid. Every value is escaped here.
     *
     * @param array<string,mixed> $vars From vars()
     *
     * @return string
     */
    private static function goodsEmailBody(array $vars): string
    {
        $details = $vars['details'];
        $html    = self::greeting($vars)
                   . '<p>' . osc_esc_html(sprintf(__('Thank you for your order from %s.'), $vars['site'])) . '</p>'
                   . '<p>' . osc_esc_html(empty($vars['free'])
                       ? sprintf(__('Order %1$s, paid on %2$s by %3$s.'), $vars['label'], $vars['date'], $vars['method'])
                       : sprintf(__('Order %1$s, placed on %2$s. No payment was needed.'), $vars['label'], $vars['date'])) . '</p>'
                   . self::linesHtml($details)
                   . self::addressHtml($details);
        if ($details['note'] !== '') {
            $html .= '<p>' . nl2br(osc_esc_html($details['note']), false) . '</p>';
        }
        if (!empty($vars['to_ship'])) {
            $html .= '<p>' . osc_esc_html(__('We will send you another email when your order ships.')) . '</p>';
        }
        $html .= '<p style="margin-top:24px"><a href="' . osc_esc_html($vars['order_url']) . '">'
                 . osc_esc_html(__('See your order')) . '</a></p>';
        if ($vars['url'] !== $vars['order_url']) {
            $html .= '<p><a href="' . osc_esc_html($vars['url']) . '">'
                     . osc_esc_html(__('View or print your receipt')) . '</a></p>';
        }
        if (($vars['invoice_url'] ?? '') !== '') {
            $html .= '<p><a href="' . osc_esc_html($vars['invoice_url']) . '">'
                     . osc_esc_html(sprintf(__('View invoice %s'), $vars['invoice_number'])) . '</a></p>';
        }
        if ($vars['business'] !== '') {
            $html .= '<p style="color:#666">' . nl2br(osc_esc_html($vars['business']), false) . '</p>';
        }

        return $html;
    }

    /**
     * Log a receipt that could not be sent: the exception's class and code, never its text.
     *
     * @param int       $orderId
     * @param Throwable $e
     *
     * @return void
     */
    private static function logFailure(int $orderId, Throwable $e): void
    {
        error_log(sprintf(
            'Billing: receipt for order #%d failed with %s (code %s)',
            $orderId,
            get_class($e),
            (string) $e->getCode()
        ));
    }
}

/* file end: ./oc-includes/classes/billing/Receipts.php */

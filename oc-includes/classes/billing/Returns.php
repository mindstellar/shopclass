<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\billing;

use mindstellar\admin\AdminNotices;
use mindstellar\billing\event\ReturnDecided;
use mindstellar\billing\event\ReturnRequested;
use mindstellar\boot\CoreServices;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use Throwable;

/**
 * Return requests: the buyer asks and may withdraw, the shop accepts or refuses, and an accepted
 * return is refunded through Billing::refundPart(). Each move runs under the order's row lock and
 * keeps the t_key_value index of open returns in the same transaction.
 */
final class Returns
{
    /** Longest note or answer, in characters. */
    public const TEXT_MAX = 500;

    /** Longest return instructions, in characters. */
    public const INSTRUCTIONS_MAX = 1000;

    private function __construct()
    {
    }

    /**
     * The buyer asks to return units of an order that ReturnPolicy allows, as the web form and the
     * API post it: `lines` [{line_id, qty}], `reason`, `note`. Pointers name the posted line's place,
     * and a line named twice is refused.
     *
     * @param array<mixed> $input
     *
     * @throws InvalidException at `/lines`, `/lines/<i>/line_id`, `/lines/<i>/qty`, `/reason` or `/note`
     * @throws ConflictException `open` when a return is open, `not_allowed` when the policy refuses
     * @throws NotFoundException when the order is gone
     */
    public static function requestFrom(Order $order, array $input): ReturnRequest
    {
        $text = static fn (string $field): string => is_scalar($input[$field] ?? null) ? (string) $input[$field] : '';

        return self::ask($order, is_array($input['lines'] ?? null) ? array_values($input['lines']) : array(), $text('reason'), $text('note'));
    }

    /**
     * The buyer takes back a return the shop has not answered.
     *
     * @throws ConflictException `state` once the shop answered
     * @throws NotFoundException
     */
    public static function withdraw(Order $order, int $n): ReturnRequest
    {
        return self::move($order->getId(), $n, array(ReturnRequest::REQUESTED), ReturnRequest::WITHDRAWN, OrderHistory::BY_BUYER, null);
    }

    /**
     * The shop accepts a return; the units asked must still be shipped and not refunded.
     *
     * @throws ConflictException `state` once answered, `units` when the units are no longer there
     * @throws NotFoundException
     */
    public static function accept(Order $order, int $n, int $adminId): ReturnRequest
    {
        return self::move($order->getId(), $n, array(ReturnRequest::REQUESTED), ReturnRequest::ACCEPTED, OrderHistory::BY_ADMIN, $adminId, static function (Order $fresh, ReturnRequest $return): void {
            $shipped  = $fresh->shippedQty();
            $refunded = DocumentStore::refundedQty($fresh->getId());
            foreach ($return->lines as $lineId => $qty) {
                if ($qty > ($shipped[$lineId] ?? 0) - ($refunded[$lineId] ?? 0)) {
                    throw new ConflictException(__('Some of these units were refunded meanwhile. Refuse this return and ask the buyer to ask again.'), 'units');
                }
            }
        });
    }

    /**
     * The shop refuses a return, before or after accepting it, with an answer for the buyer. Takes
     * the order's refund lock without waiting, so it cannot cross a refund of the same order.
     *
     * @throws InvalidException at `/answer`
     * @throws ConflictException `state` once refunded, withdrawn or refused; `busy` while a refund runs
     * @throws NotFoundException
     */
    public static function refuse(Order $order, int $n, string $answer, int $adminId): ReturnRequest
    {
        $answer = Receipts::plain($answer, self::TEXT_MAX + 1, true);
        if ($answer === '') {
            throw new InvalidException('/answer', 'required', __('Write an answer for the buyer'));
        }
        if (mb_strlen($answer, 'UTF-8') > self::TEXT_MAX) {
            throw new InvalidException('/answer', 'maxLength', sprintf(__('Keep the answer to at most %d characters'), self::TEXT_MAX));
        }

        return Db::withNamedLock(
            Billing::refundLockName($order->getId()),
            0,
            static fn (): ReturnRequest => self::move($order->getId(), $n, ReturnRequest::OPEN, ReturnRequest::REFUSED, OrderHistory::BY_ADMIN, $adminId, null, array('answer' => $answer)),
            static function (): never {
                throw new ConflictException(__('A refund for this order is running'), 'busy');
            }
        );
    }

    /**
     * Refund an accepted return with a part refund and its credit note. The return is marked
     * refunded in the note's own transaction; any other state moves no money.
     *
     * @param int            $amount Micros; 0 takes the units' value with their tax
     * @param array<int,int> $lines  Order line id => units, within the return's own; empty takes the return's
     * @param string         $reason Printed on the credit note
     *
     * @return CallbackResult refunded() or refundPending() once the note is made, else ignored() with a reason
     */
    public static function refund(Order $order, int $n, int $amount, array $lines, string $reason, bool $restock, bool $viaGateway, int $adminId): CallbackResult
    {
        $orderId = $order->getId();

        return Db::withNamedLock(
            Billing::refundLockName($orderId),
            2,
            static function () use ($orderId, $n, $amount, $lines, $reason, $restock, $viaGateway, $adminId): CallbackResult {
                $fresh  = OrderStore::find($orderId);
                $return = $fresh?->returnNumber($n);
                if ($fresh === null || $return === null) {
                    return CallbackResult::ignored(__('That return does not exist'));
                }
                if ($return->state !== ReturnRequest::ACCEPTED) {
                    return CallbackResult::ignored(self::conflict('refund', $return->state));
                }
                $lines = $lines === array() ? $return->lines : $lines;
                foreach ($lines as $lineId => $qty) {
                    if ($qty > ($return->lines[$lineId] ?? 0)) {
                        return CallbackResult::ignored(__('Only the units of this return can be refunded with it'));
                    }
                }
                // In the note's transaction the return must still be accepted, or a throw stores no note.
                $onNote = static function (Document $note) use ($orderId, $n, $adminId): void {
                    self::save($orderId, $n, static function (Order $o, ?ReturnRequest $before) use ($note, $adminId): array {
                        if ($before?->state === ReturnRequest::REFUNDED && $before->documentId === $note->id) {
                            return $before->toArray();
                        }
                        if ($before === null || $before->state !== ReturnRequest::ACCEPTED) {
                            throw new ConflictException(self::conflict('refund', (string) $before?->state), 'state');
                        }

                        return self::step(array('document_id' => $note->id) + $before->toArray(), ReturnRequest::REFUNDED, OrderHistory::BY_ADMIN, $adminId);
                    });
                };

                return Billing::refundPart($fresh, $amount, $lines, $reason, $restock, $viaGateway, $onNote);
            },
            static fn (): CallbackResult => CallbackResult::ignored(__('A refund for this order is already running'))
        );
    }

    /**
     * What refunding $return would make, drawn by the same composer as the credit note: the draft
     * for its units, capped at the $left still refundable, and the delivery that stays unrefunded.
     * `failed` is true when the composer threw, which a DocumentComposing listener may do with any
     * error; the error is logged and the admin is told the preview is unavailable.
     *
     * @return array{draft:array<string,mixed>|null,amount:int,shipping:int,failed:bool}
     */
    public static function refundPreview(Order $order, ReturnRequest $return, int $left): array
    {
        $id     = $order->getId();
        $draft  = null;
        $failed = false;
        $amount = min($left, (int) Invoices::linesAmount($id, $return->lines));
        if ($amount > 0) {
            try {
                $draft = Invoices::partDraft($order, $amount, $return->lines, '', array());
            } catch (Throwable $e) {
                $failed = true;
                error_log(sprintf('Billing: the return draft of order #%d threw %s: %s', $id, get_class($e), $e->getMessage()));
            }
        }
        $shipping = 0;
        foreach ((array) (DocumentStore::invoiceOf($id)?->data['lines'] ?? array()) as $line) {
            if (is_array($line) && ($line['kind'] ?? '') === OrderLineStore::KIND_SHIPPING) {
                $shipping += (int) ($line['amount'] ?? 0);
            }
        }

        return array('draft' => $draft, 'amount' => $draft === null ? 0 : (int) $draft['amount'], 'shipping' => $shipping, 'failed' => $failed);
    }

    /**
     * An order was refunded in full: its open return closes as refunded, with the newest credit
     * note. Never throws, as the money has already moved.
     */
    public static function orderRefunded(int $orderId): void
    {
        try {
            $order  = OrderStore::find($orderId);
            $return = $order?->openReturn();
            if ($return === null) {
                return;
            }
            $noteId = null;
            foreach (DocumentStore::forOrder($orderId) as $doc) {
                $noteId = $doc->isCreditNote() ? $doc->id : $noteId;
            }
            self::move($orderId, $return->n, ReturnRequest::OPEN, ReturnRequest::REFUNDED, OrderHistory::BY_SYSTEM, null, null, array('document_id' => $noteId));
        } catch (ConflictException) {
            return;
        } catch (Throwable $e) {
            error_log(sprintf('Billing: the open return of order #%d could not close: %s (code %s)', $orderId, get_class($e), (string) $e->getCode()));
        }
    }

    /**
     * What the buyer is told to do once the shop accepts: plain text, as the admin typed it.
     */
    public static function instructions(): string
    {
        return Receipts::plain((string) osc_get_preference(ReturnPolicy::NOTE_PREF), self::INSTRUCTIONS_MAX, true);
    }

    /**
     * @param list<mixed> $rows Each {line_id, qty} as posted
     */
    private static function ask(Order $order, array $rows, string $reason, string $note): ReturnRequest
    {
        $note   = Receipts::plain($note, self::TEXT_MAX + 1, true);
        $wanted = array();
        $place  = array();
        $errors = array();
        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : array();
            $id  = filter_var($row['line_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            $num = filter_var($row['qty'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if ($id === false) {
                $errors[] = self::error("/lines/$i/line_id", 'unknown', __('That item is not on this order'));
            } elseif (isset($wanted[$id])) {
                $errors[] = self::error("/lines/$i/line_id", 'invalid', __('Name each item once'));
            } elseif ($num === false) {
                $errors[] = self::error("/lines/$i/qty", 'minimum', __('Choose how many to return'));
            } else {
                $wanted[$id] = $num;
                $place[$id]  = $i;
            }
        }
        if ($rows === array()) {
            $errors[] = self::error('/lines', 'empty', __('Choose at least one item to return'));
        }
        if (!in_array($reason, ReturnRequest::REASONS, true)) {
            $errors[] = self::error('/reason', 'unknown', __('Choose a reason'));
        }
        if (mb_strlen($note, 'UTF-8') > self::TEXT_MAX) {
            $errors[] = self::error('/note', 'maxLength', sprintf(__('Keep the note to at most %d characters'), self::TEXT_MAX));
        }
        if ($errors !== array()) {
            throw InvalidException::all($errors);
        }

        return self::save($order->getId(), null, static function (Order $fresh, ?ReturnRequest $before, array $list) use ($wanted, $place, $reason, $note): array {
            $policy = ReturnPolicy::of($fresh);
            if ($fresh->openReturn() !== null) {
                throw new ConflictException($policy->why(), 'open');
            }
            if (!$policy->allowed()) {
                throw new ConflictException($policy->why(), 'not_allowed');
            }
            $left   = $policy->lines();
            $errors = array();
            foreach ($wanted as $id => $qty) {
                if (!isset($left[$id])) {
                    $errors[] = self::error("/lines/{$place[$id]}/line_id", 'unknown', __('That item is not on this order'));
                } elseif ($qty > $left[$id]) {
                    $errors[] = self::error("/lines/{$place[$id]}/qty", 'maximum', sprintf(__('At most %d can be returned'), $left[$id]));
                }
            }
            if ($errors !== array()) {
                throw InvalidException::all($errors);
            }
            $n = 1;
            foreach ($list as $entry) {
                $n = max($n, (int) ($entry['n'] ?? 0) + 1);
            }

            return self::step(
                array('n' => $n, 'state' => '', 'lines' => $wanted, 'reason' => $reason, 'note' => $note, 'answer' => '', 'document_id' => null, 'steps' => array()),
                ReturnRequest::REQUESTED,
                OrderHistory::BY_BUYER,
                $fresh->getUserId()
            );
        });
    }

    /**
     * Move return $n from one of $from to $to, under the order's row lock.
     *
     * @param string[]                                $from
     * @param (callable(Order,ReturnRequest):void)|null $check Throws to refuse the move
     * @param array<string,mixed>                     $set   Fields stored with the move
     */
    private static function move(int $orderId, int $n, array $from, string $to, string $by, ?int $id, ?callable $check = null, array $set = array()): ReturnRequest
    {
        return self::save($orderId, $n, static function (Order $fresh, ?ReturnRequest $before) use ($from, $to, $by, $id, $check, $set): array {
            if ($before === null || !in_array($before->state, $from, true)) {
                throw new ConflictException(self::conflict($to === ReturnRequest::WITHDRAWN ? 'withdraw' : 'answer', (string) $before?->state), 'state');
            }
            if ($check !== null) {
                $check($fresh, $before);
            }

            return self::step($set + $before->toArray(), $to, $by, $by === OrderHistory::BY_BUYER ? $fresh->getUserId() : $id);
        });
    }

    /**
     * Write one return under the order's row lock: $change gets the order as locked and the return
     * ($n null for a new one) and gives the entry to store. The index follows in the same transaction,
     * and the event and admin notice after the commit.
     *
     * @param callable(Order,?ReturnRequest,list<array<string,mixed>>):array<string,mixed> $change
     *
     * @throws NotFoundException when the order or return $n is gone
     */
    private static function save(int $orderId, ?int $n, callable $change): ReturnRequest
    {
        $saved = null;
        $found = OrderStore::withMeta($orderId, static function (array $meta) use ($orderId, $n, $change, &$saved): array {
            $order = OrderStore::find($orderId);
            if ($order === null) {
                return $meta;
            }
            $list = is_array($meta[OrderStore::RETURNS] ?? null) ? array_values(array_filter($meta[OrderStore::RETURNS], 'is_array')) : array();
            $at   = null;
            foreach ($list as $i => $entry) {
                if ($n !== null && (int) ($entry['n'] ?? 0) === $n) {
                    $at = $i;
                }
            }
            if ($n !== null && $at === null) {
                return $meta;
            }
            $before = $at === null ? null : ReturnRequest::fromArray($list[$at]);
            $after  = ReturnRequest::fromArray($change($order, $before, $list));
            if ($before !== null && $before->toArray() === $after->toArray()) {
                $saved = $after;

                return $meta;
            }
            if ($at === null) {
                $list[] = $after->toArray();
            } else {
                $list[$at] = $after->toArray();
            }
            $meta[OrderStore::RETURNS] = $list;
            ReturnIndex::write($orderId, $after);
            Db::afterCommit(static fn () => self::announce($order, $before, $after));
            $saved = $after;

            return $meta;
        });
        if (!$found || $saved === null) {
            throw new NotFoundException(__('That return does not exist'));
        }

        return $saved;
    }

    /**
     * $entry moved to $to, with the step appended.
     *
     * @param array<string,mixed> $entry
     *
     * @return array<string,mixed>
     */
    private static function step(array $entry, string $to, string $by, ?int $id): array
    {
        $steps   = is_array($entry['steps'] ?? null) ? array_values($entry['steps']) : array();
        $steps[] = array('state' => $to, 'at' => date('Y-m-d H:i:s'), 'by' => $by, 'id' => $by === OrderHistory::BY_SYSTEM ? null : $id);

        return array('state' => $to, 'steps' => $steps) + $entry;
    }

    /**
     * After the commit: the typed event, and the admin notice raised on a request and cleared once answered.
     */
    private static function announce(Order $order, ?ReturnRequest $before, ReturnRequest $after): void
    {
        $notice = 'order_return:' . $order->getId();
        if ($before === null) {
            AdminNotices::getInstance()->raise('info', sprintf(__('Order #%d: the buyer asked to return items.'), $order->getId()), array(
                'id'         => $notice,
                'link'       => '?page=billing&action=order&id=' . $order->getId(),
                'link_label' => __('Open the order'),
                'menu'       => 'billing',
                'submenu'    => 'billing_orders',
                'source'     => __('Orders'),
            ));
            CoreServices::dispatcher()->dispatch(new ReturnRequested($order->getId(), $order->getUserId(), $after->n));

            return;
        }
        if ($before->state === ReturnRequest::REQUESTED) {
            AdminNotices::getInstance()->clear($notice);
        }
        CoreServices::dispatcher()->dispatch(new ReturnDecided($order->getId(), $order->getUserId(), $after->n, $after->state));
    }

    /**
     * Why a move cannot start from $state.
     *
     * @param string $action withdraw, answer or refund
     */
    private static function conflict(string $action, string $state): string
    {
        return match (true) {
            $state === ReturnRequest::WITHDRAWN => __('The buyer withdrew this return'),
            $state === ReturnRequest::REFUNDED  => __('This return is already refunded'),
            $action === 'withdraw'              => __('The shop has already answered this return'),
            $action === 'refund' && $state === ReturnRequest::REQUESTED => __('Accept this return before refunding it'),
            $action === 'refund' && $state === ReturnRequest::REFUSED   => __('This return was refused'),
            default                             => __('This return was already answered'),
        };
    }

    /**
     * @return array{pointer:string,code:string,message:string}
     */
    private static function error(string $pointer, string $code, string $message): array
    {
        return array('pointer' => $pointer, 'code' => $code, 'message' => $message);
    }
}

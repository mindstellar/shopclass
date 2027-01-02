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

/**
 * One entry of an order's `_returns` list, read-only. Returns changes them.
 */
final class ReturnRequest
{
    public const REQUESTED = 'requested';
    public const ACCEPTED  = 'accepted';
    public const REFUSED   = 'refused';
    public const WITHDRAWN = 'withdrawn';
    public const REFUNDED  = 'refunded';

    public const STATES = array(self::REQUESTED, self::ACCEPTED, self::REFUSED, self::WITHDRAWN, self::REFUNDED);

    /** States a return is still open in: one per order at a time. */
    public const OPEN = array(self::REQUESTED, self::ACCEPTED);

    /** Reason ids, in the order the form lists them. */
    public const REASONS = array('damaged', 'wrong_item', 'not_as_described', 'changed_mind', 'other');

    /**
     * @param array<int,int>                                                  $lines Order line id => units
     * @param list<array{state:string,at:string,by:string,id:int|null}>       $steps Oldest first
     */
    private function __construct(
        public readonly int $n,
        public readonly string $state,
        public readonly array $lines,
        public readonly string $reason,
        public readonly string $note,
        public readonly string $answer,
        public readonly ?int $documentId,
        public readonly array $steps
    ) {
    }

    /**
     * Build from a stored entry; missing or malformed fields read as empty.
     *
     * @param array<string,mixed> $entry
     */
    public static function fromArray(array $entry): self
    {
        $lines = array();
        foreach (is_array($entry['lines'] ?? null) ? $entry['lines'] : array() as $lineId => $qty) {
            if ((int) $lineId > 0 && (int) $qty > 0) {
                $lines[(int) $lineId] = (int) $qty;
            }
        }
        $steps = array();
        foreach (is_array($entry['steps'] ?? null) ? $entry['steps'] : array() as $step) {
            if (is_array($step) && isset($step['state'])) {
                $steps[] = array(
                    'state' => (string) $step['state'],
                    'at'    => (string) ($step['at'] ?? ''),
                    'by'    => (string) ($step['by'] ?? OrderHistory::BY_SYSTEM),
                    'id'    => isset($step['id']) ? (int) $step['id'] : null,
                );
            }
        }
        $state = (string) ($entry['state'] ?? '');

        return new self(
            (int) ($entry['n'] ?? 0),
            in_array($state, self::STATES, true) ? $state : self::REQUESTED,
            $lines,
            (string) ($entry['reason'] ?? ''),
            (string) ($entry['note'] ?? ''),
            (string) ($entry['answer'] ?? ''),
            isset($entry['document_id']) && (int) $entry['document_id'] > 0 ? (int) $entry['document_id'] : null,
            $steps
        );
    }

    /**
     * The reason ids with their labels, in form order.
     *
     * @return array<string,string>
     */
    public static function reasonLabels(): array
    {
        return array(
            'damaged'          => __('Damaged or faulty'),
            'wrong_item'       => __('Wrong item sent'),
            'not_as_described' => __('Not as described'),
            'changed_mind'     => __('Changed my mind'),
            'other'            => __('Other'),
        );
    }

    public function reasonLabel(): string
    {
        return self::reasonLabels()[$this->reason] ?? $this->reason;
    }

    /**
     * The admin's word for a state.
     */
    public static function adminLabel(string $state): string
    {
        return match ($state) {
            self::REQUESTED => __('Waiting for you'),
            self::ACCEPTED  => __('Accepted'),
            self::REFUSED   => __('Refused'),
            self::WITHDRAWN => __('Withdrawn'),
            self::REFUNDED  => __('Refunded'),
            default         => $state,
        };
    }

    /**
     * The admin status badge tone of a state.
     */
    public static function adminBadge(string $state): string
    {
        return match ($state) {
            self::REQUESTED => 'pending',
            self::ACCEPTED  => 'shipped',
            self::REFUNDED  => 'refunded',
            default         => 'cancelled',
        };
    }

    /**
     * The admin history line of this return's step into $state.
     *
     * @param array<int,string> $titles Order line id => title
     * @param string            $refund The credit note's amount and number, '' when there is none
     */
    public function adminStep(string $state, array $titles, string $refund = ''): string
    {
        return match ($state) {
            self::REQUESTED => sprintf(__('Return %1$d asked: %2$s'), $this->n, $this->summary($titles)),
            self::ACCEPTED  => sprintf(__('Return %d accepted'), $this->n),
            self::REFUSED   => sprintf(__('Return %d refused'), $this->n),
            self::WITHDRAWN => sprintf(__('Return %d withdrawn'), $this->n),
            default         => $refund === '' ? sprintf(__('Return %d refunded'), $this->n) : sprintf(__('Return %1$d refunded: %2$s'), $this->n, $refund),
        };
    }

    /**
     * The shopper's word for a state, as the order list and the guest page print it.
     */
    public static function shopperLabel(string $state): string
    {
        return match ($state) {
            self::REQUESTED => _m('Return asked'),
            self::ACCEPTED  => _m('Return accepted'),
            self::REFUSED   => _m('Return not accepted'),
            self::WITHDRAWN => _m('Return withdrawn'),
            self::REFUNDED  => _m('Return refunded'),
            default         => $state,
        };
    }

    /**
     * The shopper's status block tone of a state: wait, ok, no or done.
     */
    public static function shopperTone(string $state): string
    {
        return match ($state) {
            self::ACCEPTED => 'ok',
            self::REFUSED  => 'no',
            self::REFUNDED => 'done',
            default        => 'wait',
        };
    }

    /**
     * The units asked, on one line: "2 × Tee, 1 × Mug".
     *
     * @param array<int,string> $titles Order line id => title; a line with none reads as its id
     */
    public function summary(array $titles): string
    {
        $parts = array();
        foreach ($this->lines as $lineId => $qty) {
            $parts[] = sprintf(/* translators: %1$d: how many units, %2$s: the item's title */ __('%1$d × %2$s'), $qty, $titles[$lineId] ?? '#' . $lineId);
        }

        return implode(', ', $parts);
    }

    /**
     * When the buyer asked.
     */
    public function askedAt(): string
    {
        return $this->step(self::REQUESTED)['at'] ?? '';
    }

    /**
     * When the return left `requested` last, or null while it waits.
     */
    public function decidedAt(): ?string
    {
        $last = $this->steps === array() ? null : $this->steps[count($this->steps) - 1];

        return $last === null || $last['state'] === self::REQUESTED ? null : $last['at'];
    }

    /**
     * The newest step into $state, or null.
     *
     * @return array{state:string,at:string,by:string,id:int|null}|null
     */
    public function step(string $state): ?array
    {
        $found = null;
        foreach ($this->steps as $step) {
            if ($step['state'] === $state) {
                $found = $step;
            }
        }

        return $found;
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::OPEN, true);
    }

    /**
     * The entry as it is stored.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array(
            'n'           => $this->n,
            'state'       => $this->state,
            'lines'       => $this->lines,
            'reason'      => $this->reason,
            'note'        => $this->note,
            'answer'      => $this->answer,
            'document_id' => $this->documentId,
            'steps'       => $this->steps,
        );
    }
}

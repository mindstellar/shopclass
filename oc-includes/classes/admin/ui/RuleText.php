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

namespace mindstellar\admin\ui;

/**
 * The rules a custom field can have ("show only when", "required only when") and their words.
 */
final class RuleText
{
    /**
     * @return array<string,string> rule => its sentence; %s is the condition
     */
    public static function sentences(): array
    {
        return array('show_when' => __('Shown only when %s'), 'required_when' => __('Required only when %s'));
    }

    /**
     * @return array<string,string> operator => its words; FieldValidator::evaluateCondition() applies them
     */
    public static function ops(): array
    {
        return array('eq' => __('is'), 'neq' => __('is not'), 'filled' => __('is filled'), 'gt' => __('is greater than'), 'lt' => __('is less than'));
    }

    /**
     * One rule as a sentence, for example "Shown only when Transmission is Automatic".
     *
     * @param array<string,mixed> $cond  the saved condition: op and value
     * @param string              $other the name of the field it checks
     */
    public static function line(string $rule, array $cond, string $other): string
    {
        $ops = self::ops();
        $op  = isset($ops[$cond['op'] ?? '']) ? $cond['op'] : 'eq';

        return sprintf(self::sentences()[$rule], trim($other . ' ' . $ops[$op] . ' ' . ($op === 'filled' ? '' : (string) ($cond['value'] ?? ''))));
    }
}

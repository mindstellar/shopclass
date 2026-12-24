<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

if (!defined('OC_ADMIN') || !OC_ADMIN) {
    exit;
}

// Merge missing and empty labels, and group places that share the same name.
return static function (array $rows, string $key): array {
    $out = [];
    foreach ($rows as $row) {
        $label = (string) ($row[$key] ?? '') !== '' ? (string) $row[$key] : __('Unknown');
        $out[$label] = ($out[$label] ?? 0) + (int) $row['num'];
    }

    return $out;
};

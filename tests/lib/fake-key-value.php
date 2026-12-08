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
 * t_key_value in memory, for a test with no database. Load it before anything uses the real class.
 * tests/unit/core/test-boot.php runs the same calls on this and on the real one.
 */

declare(strict_types=1);

namespace mindstellar\model;

use mindstellar\base\Model;
use mindstellar\database\DbException;

require_once dirname(__DIR__, 2) . '/oc-includes/vendor/autoload.php';

/**
 * Local fake: the real class is final, is made with new, and works only on a table.
 * It does not check the form of a group or key; a method it lacks stops the test.
 */
final class KeyValue extends Model
{
    /** @var array<string,array<string,array<string,mixed>>> group => key => value, state, created, updated, expires */
    public static array $rows = [];

    /** Calls so far, each one a query of the real class. */
    public static int $calls = 0;

    /** When true every call fails, as with the database down. */
    public static bool $broken = false;

    public function get(string $group, string $key, ?int $now = null): ?array
    {
        self::called();

        return self::live($group, $now)[$key] ?? null;
    }

    public function group(string $group, int $limit = 1000, ?int $now = null): array
    {
        self::called();
        $rows = self::live($group, $now);
        ksort($rows, SORT_STRING);

        return array_slice($rows, 0, max(1, $limit), true);
    }

    public function set(string $group, string $key, ?string $value, ?int $expiresAt = null, ?string $state = null, ?int $now = null): void
    {
        self::called();
        $now = $now ?? time();
        $old = self::$rows[$group][$key] ?? null;

        self::$rows[$group][$key] = self::row($value, $state, $old['created'] ?? $now, $old === null ? null : $now, $expiresAt);
    }

    public function delete(string $group, string $key, ?string $onlyState = null, ?string $onlyValue = null): int
    {
        self::called();
        $row = self::$rows[$group][$key] ?? null;
        if ($row === null || ($onlyState !== null && $row['state'] !== $onlyState) || ($onlyValue !== null && $row['value'] !== $onlyValue)) {
            return 0;
        }
        unset(self::$rows[$group][$key]);

        return 1;
    }

    public function claim(
        string $group,
        string $key,
        int $expiresAt,
        string $state = 'locked',
        ?string $value = null,
        ?int $now = null,
        ?int $staleBefore = null
    ): bool {
        self::called();
        $now  = $now ?? time();
        $held = self::live($group, $now)[$key] ?? null;
        if ($held !== null && !($staleBefore !== null && $held['state'] === $state && $held['created'] < $staleBefore)) {
            return false;
        }
        self::$rows[$group][$key] = self::row($value, $state, $now, null, $expiresAt);

        return true;
    }

    /** @return array<string,array<string,mixed>> the rows of a group that have not expired */
    private static function live(string $group, ?int $now): array
    {
        return array_filter(
            self::$rows[$group] ?? [],
            static fn (array $row): bool => $row['expires'] === null || $row['expires'] > ($now ?? time())
        );
    }

    /** @return array<string,mixed> */
    private static function row(?string $value, ?string $state, int $created, ?int $updated, ?int $expires): array
    {
        return ['value' => $value, 'state' => $state, 'created' => $created, 'updated' => $updated, 'expires' => $expires];
    }

    private static function called(): void
    {
        self::$calls++;
        if (self::$broken) {
            throw new DbException('database is down');
        }
    }
}

/* file end: ./tests/lib/fake-key-value.php */

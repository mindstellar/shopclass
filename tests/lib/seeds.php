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
 * Row builders for rows that many tests write by hand. Each writes with raw SQL on the admin
 * connection and returns the new id; the model under test reads the row back.
 * Overrides are column names. The value 'NOW()' or 'CURDATE()' is written as that SQL.
 *
 * seed_order() is the exception: it goes through OrderStore and OrderLineStore.
 */

require_once __DIR__ . '/scratchdb.php';

if (!function_exists('seeds_insert')) {
    /**
     * Insert one row from column => value and return the insert id (0 for a table with none).
     *
     * @param array<string, int|float|string|null> $row
     */
    function seeds_insert(mysqli $admin, string $table, array $row): int
    {
        $cols  = array();
        $marks = array();
        $types = '';
        $vals  = array();
        foreach ($row as $col => $value) {
            $cols[] = $col;
            if ($value === 'NOW()' || $value === 'CURDATE()') {
                $marks[] = $value;
                continue;
            }
            $marks[] = '?';
            $types  .= is_int($value) ? 'i' : (is_float($value) ? 'd' : 's');
            $vals[]  = $value;
        }

        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $marks) . ')',
            $types,
            $vals
        );
    }
}

if (!function_exists('seed_admin')) {
    /** An admin account. Overrides: s_name, s_password, s_email, s_secret, b_moderator. */
    function seed_admin(mysqli $admin, string $username = 'a', array $overrides = array()): int
    {
        return seeds_insert($admin, 't_admin', array_merge(array(
            's_name'      => ucfirst($username),
            's_username'  => $username,
            's_password'  => str_repeat('x', 60),
            's_email'     => $username . '@example.test',
            'b_moderator' => 0,
        ), $overrides));
    }
}

if (!function_exists('seed_item_meta')) {
    /** One custom field value of a listing; $multi is the part of a multi-value field. Returns 0. */
    function seed_item_meta(mysqli $admin, int $itemId, int $fieldId, ?string $value, string $multi = ''): int
    {
        return seeds_insert($admin, 't_item_meta', array(
            'fk_i_item_id'  => $itemId,
            'fk_i_field_id' => $fieldId,
            's_value'       => $value,
            's_multi'       => $multi,
        ));
    }
}

if (!function_exists('seed_alert')) {
    /** A search alert, active and daily. Overrides: fk_i_user_id, s_search, s_secret, b_active, e_type, dt_date, fk_i_item_id. */
    function seed_alert(mysqli $admin, string $email = 'alert@example.test', array $overrides = array()): int
    {
        return seeds_insert($admin, 't_alerts', array_merge(array(
            's_email'      => $email,
            'fk_i_user_id' => null,
            's_search'     => '{}',
            's_secret'     => 'x',
            'b_active'     => 1,
            'e_type'       => 'DAILY',
            'dt_date'      => 'NOW()',
        ), $overrides));
    }
}

if (!function_exists('seed_comment')) {
    /** A visible comment on a listing. Overrides: s_title, s_author_name, s_author_email, s_body, b_enabled, b_active, b_spam, fk_i_user_id, i_rating, dt_pub_date. */
    function seed_comment(mysqli $admin, int $itemId, array $overrides = array()): int
    {
        return seeds_insert($admin, 't_item_comment', array_merge(array(
            'fk_i_item_id'   => $itemId,
            'dt_pub_date'    => 'NOW()',
            's_title'        => 'A comment',
            's_author_name'  => 'Bo',
            's_author_email' => 'bo@example.test',
            's_body'         => 'Hello',
            'b_enabled'      => 1,
            'b_active'       => 1,
            'b_spam'         => 0,
            'fk_i_user_id'   => null,
            'i_rating'       => null,
        ), $overrides));
    }
}

if (!function_exists('seed_resource')) {
    /** A resource row for any owner type ('item', 'user' and so on). Overrides: s_name, s_extension, s_content_type, s_path, s_storage, pk_i_id. */
    function seed_resource(mysqli $admin, string $ownerType, int $ownerId, array $overrides = array()): int
    {
        return seeds_insert($admin, 't_resource', array_merge(array(
            's_owner_type'   => $ownerType,
            'i_owner_id'     => $ownerId,
            's_name'         => 'photo',
            's_extension'    => 'jpg',
            's_content_type' => 'image/jpeg',
            's_path'         => 'oc-content/uploads/0/',
            's_storage'      => 'local',
            'dt_created'     => 'NOW()',
        ), $overrides));
    }
}

if (!function_exists('seed_city_area')) {
    /** An area of a city; pass $id to fix its number. */
    function seed_city_area(mysqli $admin, int $cityId, string $name = 'Downtown', ?int $id = null): int
    {
        return seeds_insert($admin, 't_city_area', array_merge(
            $id === null ? array() : array('pk_i_id' => $id),
            array('fk_i_city_id' => $cityId, 's_name' => $name)
        ));
    }
}

if (!function_exists('seed_ban_rule')) {
    /** A ban rule. Overrides: s_scope, dt_expires. */
    function seed_ban_rule(mysqli $admin, string $name = 'rule', string $ip = '', string $email = '', array $overrides = array()): int
    {
        return seeds_insert($admin, 't_ban_rule', array_merge(array('s_name' => $name, 's_ip' => $ip, 's_email' => $email), $overrides));
    }
}

if (!function_exists('seed_meta_group')) {
    /**
     * A custom-field group (a form). Options: slug, position, meta (JSON text), fields (field ids,
     * kept in the order given) and categories (category ids).
     *
     * @param array{slug?: string, position?: int, meta?: ?string, fields?: list<int>, categories?: list<int>} $options
     */
    function seed_meta_group(mysqli $admin, string $name, array $options = array()): int
    {
        $id = seeds_insert($admin, 't_meta_group', array(
            's_name'     => $name,
            's_slug'     => $options['slug'] ?? strtolower($name),
            'i_position' => $options['position'] ?? 0,
            's_meta'     => $options['meta'] ?? null,
        ));
        foreach (array_values($options['fields'] ?? array()) as $position => $fieldId) {
            seeds_insert($admin, 't_meta_group_fields', array('fk_i_group_id' => $id, 'fk_i_field_id' => $fieldId, 'i_position' => $position));
        }
        foreach ($options['categories'] ?? array() as $categoryId) {
            seeds_insert($admin, 't_meta_group_categories', array('fk_i_group_id' => $id, 'fk_i_category_id' => $categoryId));
        }

        return $id;
    }
}

if (!function_exists('seed_item_stats')) {
    /** The stats row of a listing, dated today. Overrides: any counter column, dt_date. Returns 0. */
    function seed_item_stats(mysqli $admin, int $itemId, array $overrides = array()): int
    {
        return seeds_insert($admin, 't_item_stats', array_merge(array('fk_i_item_id' => $itemId, 'dt_date' => 'CURDATE()'), $overrides));
    }
}

if (!function_exists('seed_order')) {
    /**
     * A goods order with these lines, made through OrderStore and OrderLineStore. The total is the
     * sum of the line amounts (micros).
     *
     * Options: gateway ('offline'), currency ('USD'), meta (order meta, '_kind' is goods unless
     * given), paid (true: Billing::markPaid(); 'settle': OrderStore::settle() only; false: left
     * pending), stock (true: OrderStock::take() before paying).
     *
     * @param list<array<string, mixed>> $lines
     * @param array{gateway?: string, currency?: string, meta?: array<string, mixed>, paid?: bool|string, stock?: bool} $options
     */
    function seed_order(int $userId, array $lines, array $options = array()): \mindstellar\billing\Order
    {
        $total = array_sum(array_column($lines, 'amount'));
        $order = \mindstellar\billing\OrderStore::create(
            $userId,
            $options['gateway'] ?? 'offline',
            (int) $total,
            $options['currency'] ?? 'USD',
            0,
            ($options['meta'] ?? array()) + array('_kind' => \mindstellar\billing\Order::KIND_GOODS)
        );
        \mindstellar\billing\OrderLineStore::add($order->getId(), $lines);
        if (!empty($options['stock'])) {
            \mindstellar\billing\OrderStock::take($order->getId());
        }
        $paid = $options['paid'] ?? true;
        if ($paid === 'settle') {
            \mindstellar\billing\OrderStore::settle($order->getId(), \mindstellar\billing\Order::STATUS_PAID, 'ref-' . $order->getId());
        } elseif ($paid) {
            \mindstellar\billing\Billing::markPaid($order, 'ref-' . $order->getId());
        }

        return \mindstellar\billing\OrderStore::find($order->getId());
    }
}

if (!function_exists('seed_return')) {
    /**
     * A return request as the buyer's form posts it, through Returns::requestFrom().
     *
     * @param array<int,int> $lines Order line id => units, in the order they are posted
     */
    function seed_return(\mindstellar\billing\Order $order, array $lines, string $reason, string $note): \mindstellar\billing\ReturnRequest
    {
        $rows = array();
        foreach ($lines as $lineId => $qty) {
            $rows[] = array('line_id' => $lineId, 'qty' => $qty);
        }

        return \mindstellar\billing\Returns::requestFrom($order, array('lines' => $rows, 'reason' => $reason, 'note' => $note));
    }
}

/* file end: ./tests/lib/seeds.php */

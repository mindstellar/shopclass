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

namespace mindstellar\category;

use mindstellar\exception\InvalidException;
use mindstellar\model\Resource;
use mindstellar\storage\ResourceLocator;
use mindstellar\utility\Utils;
use mindstellar\widgets\WidgetConfig;

/**
 * A category's picture, chosen in the media picker and kept in t_category.s_icon as a site path
 * or an image link. A picture uploaded to this site is served in the media sizes; a link has one size.
 */
final class CategoryPicture
{
    /** The sizes a picture comes in, as the media size names. */
    public const SIZES = ['thumbnail', 'preview', 'normal'];

    /** Room in t_category.s_icon. */
    private const MAX = 250;

    /** @var array<string,array<string,mixed>|null> stored value => its upload row, or null for none */
    private static array $rows = [];

    /**
     * What a posted picture is stored as: a site path, an image link, or '' for none.
     *
     * @throws InvalidException for a value that is not an image address, or one too long to keep
     */
    public static function clean(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $kept = WidgetConfig::imageValue($value);
        if ($kept === '') {
            throw new InvalidException('/picture', 'invalid', _m('The picture needs an address that starts with http://, https:// or /.'));
        }
        if (strlen($kept) > self::MAX) {
            throw new InvalidException('/picture', 'maxLength', _m('The picture address is too long.'));
        }

        return $kept;
    }

    /**
     * The picture's address in a size, or '' when there is none or the size is unknown.
     */
    public static function url(string $value, string $size = 'preview'): string
    {
        return self::sizes($value)[$size] ?? '';
    }

    /**
     * The picture in every size, with the upload's id (0 for a link), or null when there is none.
     *
     * @return array{id:int,thumbnail:string,preview:string,normal:string}|null
     */
    public static function sizes(string $value): ?array
    {
        // A value saved before 7.2 never passed the picture check, so check it on read too.
        $value = WidgetConfig::imageValue($value);
        if ($value === '') {
            return null;
        }
        self::load([$value]);
        $row = self::$rows[$value] ?? null;
        if ($row === null) {
            $url = Utils::toAbsolute($value);

            return ['id' => 0, 'thumbnail' => $url, 'preview' => $url, 'normal' => $url];
        }

        return [
            'id'        => (int) $row['pk_i_id'],
            'thumbnail' => osc_get_resource_url($row, 'thumbnail'),
            'preview'   => osc_get_resource_url($row, 'preview'),
            'normal'    => osc_get_resource_url($row),
        ];
    }

    /**
     * Each category's picture in every size, read with at most one query.
     *
     * @param array<int,array<string,mixed>> $categories category rows
     *
     * @return array<int,array{id:int,thumbnail:string,preview:string,normal:string}> category id => sizes; a category with none is left out
     */
    public static function ofCategories(array $categories): array
    {
        $values = [];
        foreach ($categories as $category) {
            $value = trim((string) ($category['s_icon'] ?? ''));
            if ($value !== '') {
                $values[(int) $category['pk_i_id']] = $value;
            }
        }
        self::load(array_values($values));
        $out = [];
        foreach ($values as $id => $value) {
            $out[$id] = self::sizes($value);
        }

        return array_filter($out);
    }

    /**
     * Find the upload rows behind site paths not read yet, by id, in one query.
     *
     * @throws \mindstellar\database\DbException
     *
     * @param string[] $values
     */
    private static function load(array $values): void
    {
        $wanted = [];
        foreach ($values as $value) {
            if (array_key_exists($value, self::$rows)) {
                continue;
            }
            self::$rows[$value] = null;
            $file = self::uploadFile($value);
            if ($file !== null) {
                $wanted[$value] = $file;
            }
        }
        if ($wanted === []) {
            return;
        }
        $rows = (new Resource())->findMany(array_column($wanted, 'id'));
        foreach ($wanted as $value => $file) {
            foreach ($rows as $row) {
                if ((string) $row['s_path'] === $file['path'] && ResourceLocator::baseName($row) === (string) $file['id']
                    && strtolower((string) $row['s_extension']) === $file['ext']
                    && str_starts_with((string) $row['s_content_type'], 'image/')
                ) {
                    self::$rows[$value] = $row;
                }
            }
        }
    }

    /**
     * The folder, number and extension of a site path naming an uploaded file, or null.
     *
     * @return array{path:string,id:int,ext:string}|null
     */
    private static function uploadFile(string $value): ?array
    {
        if (!Utils::isSitePath($value)) {
            return null;
        }
        $base = rtrim((string) (parse_url((string) osc_base_url(), PHP_URL_PATH) ?? ''), '/') . '/';
        if (!str_starts_with($value, $base)
            || !preg_match('#^(.+/)(\d{1,10})\.([a-z0-9]{1,10})$#i', substr($value, strlen($base)), $m)
        ) {
            return null;
        }

        return ['path' => $m[1], 'id' => (int) $m[2], 'ext' => strtolower($m[3])];
    }
}

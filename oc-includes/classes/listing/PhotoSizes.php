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

namespace mindstellar\listing;

use mindstellar\image\Processor;

/**
 * The sizes a listing photo has, for srcset and the REST API. Each size is worked out from the
 * photo's own i_width and i_height and the box settings, as the upload cuts them; it reads no database.
 */
final class PhotoSizes
{
    /** Size name => the variant osc_get_resource_url() takes, smallest box first. */
    private const VARIANTS = array('thumbnail' => 'thumbnail', 'preview' => 'preview', 'normal' => '', 'original' => 'original');

    /**
     * A photo's files, smallest first; empty until its size is recorded at upload or Regenerate.
     * Equal widths are listed once, as the larger size, and the original only when it is kept, wider than normal and no watermark is set.
     *
     * @param array<string,mixed>                 $row a listing photo row of t_resource
     * @param callable(array,string):string|null $url builds a size's URL from the row and variant; default osc_get_resource_url()
     *
     * @return list<array{name:string,url:string,width:int,height:int}>
     */
    public static function candidates(array $row, ?callable $url = null): array
    {
        $real   = self::real($row);
        $normal = self::box((string) osc_normal_dimensions());
        if ($real === null || $normal === null) {
            return array();
        }

        $sizes = array('normal' => self::fit($real, $normal));
        foreach (array('thumbnail' => osc_thumbnail_dimensions(), 'preview' => osc_preview_dimensions()) as $name => $setting) {
            $box = self::box((string) $setting);
            if ($box !== null) {
                $sizes[$name] = self::fit($sizes['normal'], $box);
            }
        }
        if (osc_keep_original_image() && !self::watermarked() && $real[0] > $sizes['normal'][0]) {
            $sizes['original'] = $real;
        }

        return self::listed($sizes, static fn (string $name): string => $url === null
            ? osc_get_resource_url($row, self::VARIANTS[$name])
            : $url($row, self::VARIANTS[$name]));
    }

    /**
     * The sizes of a photo as the REST API serves it, smallest first; entries without a URL or size are dropped.
     *
     * @param array<string,mixed> $photo a REST Photo with its `sizes` list
     *
     * @return list<array{name:string,url:string,width:int,height:int}>
     */
    public static function fromRest(array $photo): array
    {
        $sizes = array();
        foreach ((array) ($photo['sizes'] ?? array()) as $size) {
            if (is_array($size) && is_string($size['url'] ?? null) && $size['url'] !== ''
                && (int) ($size['width'] ?? 0) > 0 && (int) ($size['height'] ?? 0) > 0) {
                $sizes[] = array(
                    'name'   => (string) ($size['name'] ?? ''),
                    'url'    => $size['url'],
                    'width'  => (int) $size['width'],
                    'height' => (int) $size['height'],
                );
            }
        }
        usort($sizes, static fn (array $a, array $b): int => $a['width'] <=> $b['width']);

        return $sizes;
    }

    /**
     * The size to show as src for $want: that size, or the next larger one it was merged into.
     *
     * @param list<array{name:string,url:string,width:int,height:int}> $sizes smallest first, not empty
     *
     * @return array{name:string,url:string,width:int,height:int}
     */
    public static function pick(array $sizes, string $want): array
    {
        $rank   = array_flip(array_keys(self::VARIANTS));
        $wanted = $rank[$want] ?? $rank['preview'];
        foreach ($sizes as $size) {
            if (($rank[$size['name']] ?? count($rank)) >= $wanted) {
                return $size;
            }
        }

        return end($sizes);
    }

    /**
     * The variant osc_get_resource_url() takes for a size name; unknown names read as preview.
     */
    public static function variant(string $name): string
    {
        return self::VARIANTS[$name] ?? 'preview';
    }

    /**
     * @param array<string,array{0:int,1:int}> $sizes
     * @param callable(string):string          $url
     *
     * @return list<array{name:string,url:string,width:int,height:int}>
     */
    private static function listed(array $sizes, callable $url): array
    {
        $byWidth = array();
        foreach (array_keys(self::VARIANTS) as $name) {
            if (isset($sizes[$name])) {
                $byWidth[$sizes[$name][0]] = $name;
            }
        }
        ksort($byWidth);

        $out = array();
        foreach ($byWidth as $width => $name) {
            $out[] = array('name' => $name, 'url' => $url($name), 'width' => $width, 'height' => $sizes[$name][1]);
        }

        return $out;
    }

    /**
     * Whether new photos get the site's watermark, so the unmarked original stays out of srcset.
     */
    private static function watermarked(): bool
    {
        return (bool) osc_is_watermark_text() || (bool) osc_is_watermark_image();
    }

    /**
     * The photo's own width and height, or null when it was never recorded.
     *
     * @param array<string,mixed> $row
     *
     * @return array{0:int,1:int}|null
     */
    private static function real(array $row): ?array
    {
        $width  = (int) ($row['i_width'] ?? 0);
        $height = (int) ($row['i_height'] ?? 0);

        return $width > 0 && $height > 0 ? array($width, $height) : null;
    }

    /**
     * @return array{0:int,1:int}|null null when the setting is not WIDTHxHEIGHT
     */
    private static function box(string $setting): ?array
    {
        try {
            return Processor::parseSize($setting);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The size Processor::resizeTo() writes for an image of $size in $box without enlarging it.
     * With "Keep each photo's own shape" off the file is the whole box.
     *
     * @param array{0:int,1:int} $size
     * @param array{0:int,1:int} $box
     *
     * @return array{0:int,1:int}
     */
    private static function fit(array $size, array $box): array
    {
        return osc_force_aspect_image() ? Processor::fitSize($size[0], $size[1], $box[0], $box[1], false) : $box;
    }
}

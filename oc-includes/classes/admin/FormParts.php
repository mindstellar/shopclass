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

namespace mindstellar\admin;

use AdminThemes;

/**
 * Finds and runs the settings form parts under form/ in the current admin theme, file by file, else Modern's.
 * Each part runs in its own scope and reads one array, named by the part.
 */
final class FormParts
{
    public const PAGE          = 'form/page.php';
    public const SECTION       = 'form/section.php';
    public const SECTION_LINKS = 'form/section-links.php';
    public const ERRORS        = 'form/errors.php';
    public const ACTIONS       = 'form/actions.php';
    public const ROW           = 'form/field/row.php';
    public const TRANSLATED    = 'form/field/translated.php';

    /** Field kind => its control file. */
    public const KINDS = array(
        'text'           => 'text',
        'email'          => 'text',
        'url'            => 'text',
        'tel'            => 'text',
        'number'         => 'number',
        'color'          => 'color',
        'secret'         => 'secret',
        'textarea'       => 'textarea',
        'richtext'       => 'richtext',
        'select'         => 'select',
        'radio'          => 'radio',
        'checkbox'       => 'checkbox',
        'hidden'         => 'hidden',
        'image'          => 'image',
        'category_modes' => 'category-modes',
        'custom'         => 'custom',
    );

    /** The variable each frame part reads; field parts read $field. */
    private const VARS = array(
        self::PAGE          => 'form',
        self::SECTION       => 'section',
        self::SECTION_LINKS => 'links',
        self::ERRORS        => 'errors',
        self::ACTIONS       => 'actions',
    );

    /** @var array<string,string> */
    private static array $paths = array();

    /**
     * The part runs here so it sees only its own variable.
     *
     * @param array<string,mixed> $vars
     */
    private static function run(string $file, array $vars): void
    {
        // @phpstan-ignore arguments.count
        (static function (): void {
            extract(func_get_arg(1), EXTR_SKIP);
            require func_get_arg(0);
        })($file, $vars);
    }

    /** The control part for a field kind. */
    public static function fieldPart(string $kind): string
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Unknown field kind: ' . $kind);
        }

        return 'form/field/' . self::KINDS[$kind] . '.php';
    }

    /** The part's file in the current admin theme, else Modern's. */
    public static function path(string $part): string
    {
        $key = AdminThemes::getInstance()->getCurrentThemePath() . '|' . $part;
        if (!isset(self::$paths[$key])) {
            $path = AdminThemes::partPath($part);
            if ($path === null) {
                throw new \LogicException('Form part not found: ' . $part);
            }
            self::$paths[$key] = $path;
        }

        return self::$paths[$key];
    }

    /**
     * Run a part and return its markup.
     *
     * @param array<string,mixed> $data
     */
    public static function render(string $part, array $data): string
    {
        $path  = self::path($part);
        $level = ob_get_level();
        ob_start();
        try {
            self::run($path, array(self::VARS[$part] ?? 'field' => $data));

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }
}

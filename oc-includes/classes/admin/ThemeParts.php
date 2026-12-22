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
 * Finds a part file in the current admin theme, else Modern's, and runs it with its own variables.
 */
final class ThemeParts
{
    /** @var array<string,string> */
    private static array $paths = array();

    private function __construct()
    {
    }

    /**
     * The part's file in the current admin theme, else Modern's.
     *
     * @throws \LogicException when neither has it
     */
    public static function path(string $part): string
    {
        $key = AdminThemes::getInstance()->getCurrentThemePath() . '|' . $part;
        if (!isset(self::$paths[$key])) {
            $path = AdminThemes::partPath($part);
            if ($path === null) {
                throw new \LogicException('Theme part not found: ' . $part);
            }
            self::$paths[$key] = $path;
        }

        return self::$paths[$key];
    }

    /**
     * Run a part and return its markup. On an error the buffers it opened are closed and the error goes on.
     *
     * @param array<string,mixed> $vars the part sees only these
     */
    public static function render(string $part, array $vars): string
    {
        $path = self::path($part);

        return self::capture(static function () use ($path, $vars): void {
            self::run($path, $vars);
        });
    }

    /**
     * Run a closure that prints and return what it printed. On an error the buffers it opened are closed
     * and the error goes on.
     *
     * @param \Closure():void $print
     */
    public static function capture(\Closure $print): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $print();

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }

    /**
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
}

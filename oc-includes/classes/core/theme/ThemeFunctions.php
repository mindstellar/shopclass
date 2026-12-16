<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\theme;

/**
 * Finds the function names a child theme and its parent would both declare.
 *
 * A child's functions.php is required first and the parent's second, so a name they
 * share is `Cannot redeclare` -- a compile-time fatal, which no try/catch can hold and
 * which leaves the site blank. The convention that avoids it is the parent wrapping each
 * declaration in `if (!function_exists(...))`, and a collision only matters where the
 * parent did not.
 *
 * So this reads both files rather than guessing: a guarded name in the parent is the
 * override working as intended and is not reported. Only an unguarded one is.
 *
 * Reading is lexical -- token_get_all(), never include -- because the point is to answer
 * before the file is allowed to run.
 */
final class ThemeFunctions
{
    /**
     * Top-level function declarations in $path, as name => guarded.
     *
     * "Guarded" means the declaration sits inside an `if` whose condition calls
     * function_exists() with that same name. Methods, closures and arrow functions are
     * not declarations at file scope and are skipped.
     *
     * @param string $path
     *
     * @return array<string,bool> lowercased name => guarded, empty when unreadable
     */
    public static function declaredIn($path)
    {
        if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) {
            return array();
        }

        $source = file_get_contents($path);
        if ($source === false) {
            return array();
        }

        $tokens = @token_get_all($source);
        $found = array();
        $depth = 0;
        // Brace depth at which a class/interface/trait/enum body started; a function
        // inside one is a method, not a declaration this cares about.
        $typeDepths = array();
        // Brace depth => the names that block's `if (!function_exists(...))` guards.
        $guards = array();
        // Guard names collected from the condition currently being read.
        $pending = array();
        $inCondition = false;
        $conditionDepth = 0;

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === '{') {
                $depth++;
                if ($pending !== array()) {
                    $guards[$depth] = $pending;
                    $pending        = array();
                }
                continue;
            }
            if ($token === '}') {
                unset($guards[$depth]);
                $typeDepths = array_values(array_filter($typeDepths, static function ($d) use ($depth) {
                    return $d !== $depth;
                }));
                $depth--;
                continue;
            }

            if ($inCondition) {
                if ($token === '(') {
                    $conditionDepth++;
                } elseif ($token === ')') {
                    $conditionDepth--;
                    if ($conditionDepth === 0) {
                        $inCondition = false;
                    }
                } elseif (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $pending[] = strtolower(trim($token[1], "'\""));
                }
                continue;
            }

            if (!is_array($token)) {
                continue;
            }

            if (in_array($token[0], array(T_CLASS, T_INTERFACE, T_TRAIT), true)
                || (defined('T_ENUM') && $token[0] === T_ENUM)
            ) {
                // The body opens at the next '{'; record the depth it will sit at.
                $typeDepths[] = $depth + 1;
                continue;
            }

            if ($token[0] === T_STRING && strtolower($token[1]) === 'function_exists') {
                // Collect the names this condition tests, until its parentheses close.
                $inCondition    = true;
                $conditionDepth = 0;
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === '(') {
                        $conditionDepth = 1;
                        $i              = $j;
                        break;
                    }
                }
                continue;
            }

            if ($token[0] !== T_FUNCTION) {
                continue;
            }
            if (in_array($depth, $typeDepths, true)) {
                continue; // a method
            }

            // The next meaningful token is the name; anything else is a closure.
            $name = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j])
                    && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)
                ) {
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = strtolower($tokens[$j][1]);
                }
                break;
            }
            if ($name === null) {
                continue;
            }

            $guarded = false;
            foreach ($guards as $names) {
                if (in_array($name, $names, true)) {
                    $guarded = true;
                    break;
                }
            }
            // A name declared twice in one file is already that file's own problem; the
            // guarded reading is the one that matters here.
            // @phpstan-ignore booleanOr.leftAlwaysFalse (a name may be declared twice)
            $found[$name] = isset($found[$name]) ? ($found[$name] || $guarded) : $guarded;
        }

        return $found;
    }

    /**
     * The whole number $path passes as a literal to osc_add_theme_support($feature, N); the last
     * one wins. Null when the file has none, or works the value out at run time.
     *
     * @param string $path
     * @param string $feature
     *
     * @return int|null
     */
    public static function integerSupport($path, $feature)
    {
        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $source = file_get_contents($path);
        if ($source === false) {
            return null;
        }
        $skip   = array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT);
        $tokens = array_values(array_filter(@token_get_all($source), static function ($t) use ($skip) {
            return !is_array($t) || !in_array($t[0], $skip, true);
        }));
        $found = null;
        $count = count($tokens);
        for ($i = 0; $i + 5 < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || strtolower(ltrim($t[1], '\\')) !== 'osc_add_theme_support') {
                continue;
            }
            $name = $tokens[$i + 2];
            $num  = $tokens[$i + 4];
            if ($tokens[$i + 1] === '(' && is_array($name) && $name[0] === T_CONSTANT_ENCAPSED_STRING
                && trim($name[1], '\'"') === $feature && $tokens[$i + 3] === ','
                && is_array($num) && $num[0] === T_LNUMBER && $tokens[$i + 5] === ')'
            ) {
                $found = (int) $num[1];
            }
        }

        return $found;
    }

    /**
     * The array $path passes as a literal to osc_add_theme_support($feature, [...]); the last one
     * wins. Only string keys with string or whole-number values count. Null when the file has none,
     * or works any part of it out at run time.
     *
     * @return array<string,string|int>|null
     */
    public static function arraySupport(string $path, string $feature): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $source = file_get_contents($path);
        if ($source === false) {
            return null;
        }
        $skip   = array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT);
        $tokens = array_values(array_filter(@token_get_all($source), static function ($t) use ($skip) {
            return !is_array($t) || !in_array($t[0], $skip, true);
        }));
        $found = null;
        $count = count($tokens);
        for ($i = 0; $i + 4 < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || strtolower(ltrim($t[1], '\\')) !== 'osc_add_theme_support') {
                continue;
            }
            $name = $tokens[$i + 2];
            if ($tokens[$i + 1] !== '(' || !is_array($name) || $name[0] !== T_CONSTANT_ENCAPSED_STRING
                || self::unquote($name[1]) !== $feature || $tokens[$i + 3] !== ','
            ) {
                continue;
            }
            $read = self::literalArray($tokens, $i + 4);
            if ($read !== null) {
                $found = $read;
            }
        }

        return $found;
    }

    /**
     * A `[...]` or `array(...)` literal of 'key' => 'value' pairs starting at $at and closing the call.
     *
     * @param list<mixed> $tokens without whitespace or comments
     *
     * @return array<string,string|int>|null
     */
    private static function literalArray(array $tokens, int $at): ?array
    {
        $open = $tokens[$at] ?? null;
        if ($open === '[') {
            $close = ']';
            $i     = $at + 1;
        } elseif (is_array($open) && $open[0] === T_ARRAY && ($tokens[$at + 1] ?? null) === '(') {
            $close = ')';
            $i     = $at + 2;
        } else {
            return null;
        }
        $values = array();
        $count  = count($tokens);
        while ($i < $count && $tokens[$i] !== $close) {
            $key   = $tokens[$i];
            $value = $tokens[$i + 2] ?? null;
            if (!is_array($key) || $key[0] !== T_CONSTANT_ENCAPSED_STRING
                || !is_array($tokens[$i + 1] ?? null) || $tokens[$i + 1][0] !== T_DOUBLE_ARROW
                || !is_array($value) || !in_array($value[0], array(T_CONSTANT_ENCAPSED_STRING, T_LNUMBER), true)
            ) {
                return null;
            }
            $values[self::unquote($key[1])] = $value[0] === T_LNUMBER ? (int) $value[1] : self::unquote($value[1]);
            $i += 3;
            if (($tokens[$i] ?? null) === ',') {
                $i++;
            } elseif (($tokens[$i] ?? null) !== $close) {
                return null;
            }
        }

        return ($tokens[$i + 1] ?? null) === ')' ? $values : null;
    }

    /**
     * A quoted string token without its quotes. Sizes and feature names hold no escapes.
     */
    private static function unquote(string $literal): string
    {
        return substr($literal, 1, -1);
    }

    /**
     * The function names that would make a fatal if $childPath and $parentPath both ran.
     *
     * Only a name the parent declares **unguarded** is reported: a guarded one is the
     * child overriding it, which is the whole point of a child theme.
     *
     * @param string $childPath  the child theme's functions.php
     * @param string $parentPath the parent theme's functions.php
     *
     * @return array<int,string> sorted, empty when the pair is safe
     */
    public static function collisions($childPath, $parentPath)
    {
        $child  = self::declaredIn($childPath);
        $parent = self::declaredIn($parentPath);

        $clash = array();
        foreach ($child as $name => $childGuarded) {
            if (isset($parent[$name]) && $parent[$name] === false) {
                $clash[] = $name;
            }
        }
        sort($clash);

        return $clash;
    }
}

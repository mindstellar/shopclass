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

use InvalidArgumentException;
use mindstellar\base\SharedInstance;

/**
 * What the active theme declares it can do: feature name -> arguments.
 *
 * Core has never been able to ask a theme anything, so it guesses filenames and
 * renders its own page when the guess misses. A theme registers here from its
 * functions.php, which WebThemes::loadActive() requires after the helpers are
 * defined.
 *
 * Declaring is optional at every call site: a feature nobody registered reads as
 * unsupported, and core falls back to what it did before.
 *
 * @package mindstellar\theme
 */
final class ThemeSupports
{
    use SharedInstance;

    /** @var array<string,mixed> feature arguments, keyed by feature name */
    private array $features = [];

    /** @var array<string,mixed> a parent's arguments for features the child declared too */
    private array $parentArgs = [];

    /** @var array<string,true> features whose current arguments came from the parent */
    private array $fromParent = [];

    /** True while a parent theme's functions.php is being loaded. */
    private bool $inherited = false;

    /** The active child theme's parent, '' when there is none. */
    private string $parent = '';

    /**
     * Singleton: obtain the registry through instance().
     */
    private function __construct()
    {
    }

    /**
     * @deprecated 7.0.0 Use getInstance().
     */
    public static function instance(): self
    {
        return self::getInstance();
    }

    /**
     * Declare that the active theme supports $feature.
     *
     * @param string $feature Slug, [a-z0-9_-]+, max 60 chars.
     * @param mixed  $args    Feature arguments, or true for a bare flag.
     *
     * @throws InvalidArgumentException on an invalid feature name.
     */
    public function add(string $feature, $args = true): void
    {
        if (!self::isValidFeature($feature)) {
            throw new InvalidArgumentException(
                'ThemeSupports: invalid feature name "' . $feature . '" (expected [a-z0-9_-]+, max 60 chars)'
            );
        }
        // A parent theme fills gaps; it does not overrule the child that chose it. The
        // child's functions.php is required first, so without this the newest value wins
        // and every contested feature goes to the parent.
        if ($this->inherited || $this->parentIsRunning()) {
            if (array_key_exists($feature, $this->features) && !isset($this->fromParent[$feature])) {
                $this->parentArgs[$feature] = $args;

                return;
            }
            $this->fromParent[$feature] = true;
        } elseif (isset($this->fromParent[$feature])) {
            // The child declares after its parent, such as on `init`: the parent's value is kept aside.
            $this->parentArgs[$feature] = $this->features[$feature];
            unset($this->fromParent[$feature]);
        }
        $this->features[$feature] = $args;
    }

    /**
     * The parent theme's arguments for $feature when the child declared it too, else false.
     * Lets a feature merge the two per key; get() keeps the child's whole value.
     *
     * @return mixed
     */
    public function inherited(string $feature)
    {
        return $this->parentArgs[$feature] ?? false;
    }

    /**
     * Declarations from here until endInherited() are a parent theme's: they fill in
     * features the child left unsaid and leave the rest alone.
     *
     * @return void
     */
    public function beginInherited(): void
    {
        $this->inherited = true;
    }

    /**
     * Name the active child's parent. Its later declarations, such as those its `init`
     * hook makes, also fill gaps only.
     */
    public function inheritFrom(string $theme): void
    {
        $this->parent = $theme;
    }

    /**
     * Back to ordinary declarations, where the newest value wins.
     *
     * @return void
     */
    public function endInherited(): void
    {
        $this->inherited = false;
    }

    /**
     * Declared arguments for $feature, or false when it was never registered.
     *
     * @param string $feature
     *
     * @return mixed
     */
    public function get(string $feature)
    {
        return $this->features[$feature] ?? false;
    }

    /**
     * Whether $feature was declared at all, even with false as its arguments.
     *
     * @param string $feature
     *
     * @return bool
     */
    public function has(string $feature): bool
    {
        return array_key_exists($feature, $this->features);
    }

    /**
     * Drop a declaration, leaving the feature unsupported again.
     *
     * @param string $feature
     */
    public function remove(string $feature): void
    {
        unset($this->features[$feature], $this->parentArgs[$feature], $this->fromParent[$feature]);
    }

    /**
     * Forget every registration. For tests, and for a theme switch inside one
     * request -- the admin theme previewer loads a second functions.php.
     */
    public function reset(): void
    {
        $this->features   = [];
        $this->parentArgs = [];
        $this->fromParent = [];
        $this->inherited  = false;
        $this->parent     = '';
    }

    /**
     * Whether the code running now is the parent theme's, such as a hook it added.
     */
    private function parentIsRunning(): bool
    {
        return $this->parent !== '' && class_exists('Plugins', false) && \Plugins::currentOwner() === ['theme', $this->parent];
    }

    /**
     * Whether $feature is a well-formed feature name.
     *
     * @param string $feature
     *
     * @return bool
     */
    private static function isValidFeature(string $feature): bool
    {
        return $feature !== ''
               && strlen($feature) <= 60
               && (bool) preg_match('/^[a-z0-9_-]+$/', $feature);
    }
}

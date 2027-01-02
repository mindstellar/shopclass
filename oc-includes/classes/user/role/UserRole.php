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

namespace mindstellar\user\role;

use InvalidArgumentException;

/**
 * A role a plugin registers. The label and the "what you get" line are read when shown, so they follow the locale.
 */
final class UserRole
{
    /** Sign-up forms use "member" for an account without a role. */
    public const ID_PATTERN = '/^(?!member$)[a-z][a-z0-9_]{1,31}$/D';

    private \Closure $label;

    private \Closure $about;

    private ?\Closure $link;

    private ?\Closure $linkLabel;

    private ?\Closure $noteHint;

    /**
     * @param \Closure():string      $label
     * @param \Closure():string      $about
     * @param bool                   $postsProducts holders may post products in shop mode, through server code naming the role
     * @param (\Closure():string)|null $link        where a holder starts
     * @param (\Closure():string)|null $noteHint    the line under the request's note box
     *
     * @throws InvalidArgumentException on a bad id
     */
    public function __construct(
        public readonly string $id,
        \Closure $label,
        \Closure $about,
        public readonly string $plugin = '',
        public readonly bool $public = false,
        public readonly bool $postsProducts = false,
        ?\Closure $link = null,
        ?\Closure $linkLabel = null,
        ?\Closure $noteHint = null
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('A role id is 2 to 32 letters, digits or underscores, starting with a letter. "member" is reserved. Got "' . $id . '"');
        }
        $this->label = $label;
        $this->about     = $about;
        $this->link      = $link;
        $this->linkLabel = $linkLabel;
        $this->noteHint  = $noteHint;
    }

    public function label(): string
    {
        return (string) ($this->label)();
    }

    public function about(): string
    {
        return (string) ($this->about)();
    }

    /**
     * The URL where a holder starts; '' when the plugin gave none.
     */
    public function link(): string
    {
        return $this->link === null ? '' : (string) ($this->link)();
    }

    public function linkLabel(): string
    {
        return $this->linkLabel === null ? __('Open') : (string) ($this->linkLabel)();
    }

    public function noteHint(): string
    {
        return $this->noteHint === null ? '' : (string) ($this->noteHint)();
    }
}

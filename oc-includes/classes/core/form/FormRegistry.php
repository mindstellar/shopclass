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

namespace mindstellar\form;

use InvalidArgumentException;
use mindstellar\base\Registry;
use mindstellar\fields\FieldTypeRegistry;

/**
 * The system forms core owns, such as the listing form. Each form declares its built-in
 * fields once here; the builder card, the edit panel, the store and the post form all read
 * that one list.
 */
final class FormRegistry extends Registry
{
    /** The words an admin may change on a field. */
    public const WORDS = array('label', 'help', 'placeholder');

    /** How a field may be shown. */
    public const MODES = array('required', 'optional', 'off');

    /**
     * Add a form. Each field needs name, label, group, modes and default; the rest
     * (words, levels, min, sub, width, class, legacy, choices: rule name => allowed values, the default first, control: textarea or file
     * for the Preview tab, else a text box) is optional. A form may have a slot, the place where the site's own
     * fields print: name, label, group (whose heading suits them) and after (the field it follows by default).
     *
     * @param array<string,mixed> $spec
     *
     * @throws InvalidArgumentException on a bad or duplicate id
     */
    public function register(string $id, array $spec): void
    {
        if (!self::isValidId($id)) {
            throw new InvalidArgumentException('FormRegistry: invalid form id "' . $id . '"');
        }
        if (isset($this->entries[$id])) {
            throw new InvalidArgumentException('FormRegistry: form "' . $id . '" is already registered');
        }

        $fields = array();
        foreach ($spec['fields'] ?? array() as $field) {
            $field['words'] ??= array();
            $field['width'] ??= FieldTypeRegistry::width(null);
            $fields[$field['name']] = $field;
        }

        $spec['fields']     = $fields;
        $this->entries[$id] = $spec;
    }

    /**
     * Each mode's name and the line that explains it, for the builder.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function modeWords(): array
    {
        return array(
            'required' => array(__('Required'), __('Posters must fill it in.')),
            'optional' => array(__('Optional'), __('Shown, can be left empty.')),
            'off'      => array(__('Off'), __('Not asked on the post form.')),
        );
    }

    /**
     * One declared field of a form, or null.
     *
     * @return array<string,mixed>|null
     */
    public function field(string $id, string $name): ?array
    {
        return $this->entries[$id]['fields'][$name] ?? null;
    }
}

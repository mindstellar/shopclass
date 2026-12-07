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

namespace mindstellar\form\slot;

use InvalidArgumentException;
use mindstellar\base\Registry;
use mindstellar\fields\FieldTypeRegistry;
use mindstellar\utility\Sanitize;

/**
 * The system forms core owns, such as the listing form. Each slot declares its built-in
 * fields once here; the builder card, the edit panel, the store and the post form all read
 * that one list.
 */
final class FormSlotRegistry extends Registry
{
    /** The words an admin may change on a field. */
    public const WORDS = array('label', 'help', 'placeholder');

    /** How a field may be shown. */
    public const MODES = array('required', 'optional', 'off');

    private const FIELD_NAME = '/^[a-z0-9_]{1,40}$/';

    /**
     * Add a slot. Spec keys: title, applies, note (strings), groups (id => heading) and fields, a list of
     * array('name', 'label', 'group' => a group id, 'words' => list of WORDS, 'modes' => list of MODES, 'default' => one of them,
     * optional 'levels' => level => label (a Required field asks for one), 'min' => default minimum, 'place' => true (the field also holds the place style and only-places-from-list choices),
     * 'sub' => fn(rules): string, 'width' => one of FieldTypeRegistry::WIDTHS, 'class' => CSS class names, 'legacy' => fn(rules): old preference name => value).
     *
     * @param array<string,mixed> $spec
     *
     * @throws InvalidArgumentException on a bad id, a duplicate or a bad spec
     */
    public function register(string $id, array $spec): void
    {
        if (!self::isValidId($id)) {
            throw new InvalidArgumentException('FormSlotRegistry: invalid slot id "' . $id . '"');
        }
        if (isset($this->entries[$id])) {
            throw new InvalidArgumentException('FormSlotRegistry: slot "' . $id . '" is already registered');
        }
        if (empty($spec['title']) || !is_string($spec['title'])) {
            throw new InvalidArgumentException('FormSlotRegistry: slot "' . $id . '" needs a string title');
        }
        if (empty($spec['fields']) || !is_array($spec['fields'])) {
            throw new InvalidArgumentException('FormSlotRegistry: slot "' . $id . '" declares no fields');
        }

        $fields = array();
        foreach ($spec['fields'] as $field) {
            $name = is_array($field) ? (string) ($field['name'] ?? '') : '';
            if (preg_match(self::FIELD_NAME, $name) !== 1) {
                throw new InvalidArgumentException('FormSlotRegistry: slot "' . $id . '" has a field with a bad name');
            }
            if (isset($fields[$name])) {
                throw new InvalidArgumentException('FormSlotRegistry: slot "' . $id . '" declares "' . $name . '" twice');
            }
            if (!is_string($field['label'] ?? null) || $field['label'] === '') {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" needs a string label');
            }
            $field['words'] = $field['words'] ?? array();
            if (!is_array($field['words']) || array_diff($field['words'], self::WORDS) !== array()) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" has an unknown word');
            }
            $modes = $field['modes'] ?? null;
            if (!is_array($modes) || $modes === array() || array_diff($modes, self::MODES) !== array()) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" has bad modes');
            }
            if (!in_array($field['default'] ?? null, $modes, true)) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" default is not one of its modes');
            }
            if (isset($field['levels']) && (!is_array($field['levels']) || $field['levels'] === array())) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" levels must be a list of labels');
            }
            if (isset($field['min']) && (!is_int($field['min']) || $field['min'] < 1)) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" min must be a whole number from 1');
            }
            $field['width'] ??= FieldTypeRegistry::width(null);
            if (FieldTypeRegistry::width($field['width'], '') === '') {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" has a bad width');
            }
            if (isset($field['class']) && (!is_string($field['class']) || Sanitize::classNames($field['class']) !== $field['class'])) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" has bad class names');
            }
            foreach (array('sub', 'legacy') as $key) {
                if (isset($field[$key]) && !is_callable($field[$key])) {
                    throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" ' . $key . ' must be callable');
                }
            }
            if (!is_string($field['group'] ?? null) || !isset($spec['groups'][$field['group']])) {
                throw new InvalidArgumentException('FormSlotRegistry: field "' . $name . '" needs a declared group');
            }
            $fields[$name] = $field;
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
     * One declared field of a slot, or null.
     *
     * @return array<string,mixed>|null
     */
    public function field(string $id, string $name): ?array
    {
        return $this->entries[$id]['fields'][$name] ?? null;
    }
}

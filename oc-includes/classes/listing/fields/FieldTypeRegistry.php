<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\fields;

use InvalidArgumentException;
use mindstellar\base\Registry;
use mindstellar\utility\Sanitize;

/**
 * Class FieldTypeRegistry
 *
 * Registry of custom-field types. A field type is a named input (text, dropdown,
 * a plugin's "email" or "price range", …) that core and plugins register once and
 * the field builder then offers when creating a field.
 *
 * It replaces switching on the t_meta_fields.e_type ENUM as the sole source of
 * truth. e_type is kept as the stored *storage primitive* (one of the original
 * ENUM values) so old data and third-party themes keep working unchanged; a type
 * declares which primitive it stores as via 'storage'. A type whose id is not one
 * of the built-in primitives (e.g. a plugin 'email') persists its real identity in
 * the field's s_meta ('type') while e_type holds the primitive — so no schema/ENUM
 * change is needed to add a type.
 *
 * Ids are [A-Z0-9_]+ for the built-ins (matching the historical ENUM spelling) or
 * namespaced slugs [a-z0-9_.-]{1,60} for plugin types, so the two read the same to
 * an author. Deliberately mirrors mindstellar\pages\PageTemplateRegistry and
 * mindstellar\widgets\WidgetRegistry.
 *
 * @package mindstellar\fields
 */
final class FieldTypeRegistry extends Registry
{
    /** The storage primitives — the historical e_type ENUM values a type may map to. */
    public const STORAGE_PRIMITIVES = array(
        'TEXT',
        'NUMBER',
        'TEXTAREA',
        'DROPDOWN',
        'RADIO',
        'CHECKBOX',
        'URL',
        'DATE',
        'DATEINTERVAL',
    );

    /** Widths a field may take in a post form; the first is the default. */
    public const WIDTHS = array('full', 'half');

    /** The value when it is one of WIDTHS, else the fallback. */
    public static function width(mixed $value, string $fallback = self::WIDTHS[0]): string
    {
        return in_array($value, self::WIDTHS, true) ? (string) $value : $fallback;
    }

    /** The classes a post-form field wrapper carries: its width and the admin's CSS classes. */
    public static function wrapperClass(string $width, string $class): string
    {
        return trim('oe-item-field--' . $width . ' ' . $class);
    }

    /**
     * A field's width and CSS classes as they are saved: a width that is not one of WIDTHS reads ''.
     *
     * @return array{width:string,class:string}
     */
    public static function layoutRules(string $width, string $class): array
    {
        return array('width' => self::width($width, ''), 'class' => Sanitize::classNames($class));
    }

    /**
     * The class list of a custom field's `.meta` wrapper: its width (saved, else its type's) and the
     * admin's CSS classes. Admin screens keep plain `meta`.
     *
     * @param array<string,mixed> $field
     */
    public static function metaWrapperClass(array $field, bool $admin): string
    {
        if ($admin) {
            return 'meta';
        }

        return 'meta oe-item-field ' . self::wrapperClass(self::fieldWidth($field), (string) ($field['class'] ?? ''));
    }

    /**
     * A custom field's width: the saved one, else its type's.
     *
     * @param array<string,mixed> $field
     */
    public static function fieldWidth(array $field): string
    {
        $typeWidth = self::width(self::getInstance()->get(osc_field_resolve_type($field))['width'] ?? null);

        return self::width($field['width'] ?? null, $typeWidth);
    }

    /**
     * Register a field type.
     *
     * $spec keys:
     *   'label'      => string   Shown in the builder's type picker. Required.
     *   'storage'    => string   Which STORAGE_PRIMITIVE the value is stored as.
     *                            Defaults to the id when the id is itself a
     *                            primitive, otherwise 'TEXT'.
     *   'group'      => string   Optional palette grouping label (e.g. 'Basic',
     *                            'Choice', 'Advanced').
     *   'icon'       => string   Optional bootstrap-icon name for the palette.
     *   'has_options'=> bool     Whether the type uses the comma-separated options
     *                            list (DROPDOWN/RADIO/MULTISELECT). Default false.
     *   'config'     => string[] Optional s_meta config keys the builder exposes for
     *                            this type (e.g. ['placeholder','help_text','min']).
     *   'input_type' => string   Optional native HTML input type the field renders as
     *                            ('email', 'url', 'number', 'tel', …). The browser
     *                            then validates the value and offers the matching
     *                            mobile keyboard; themes style the element as usual.
     *                            Omit for types that are not a plain <input>.
     *   'width'      => string   Default form width, one of WIDTHS. Default (and for
     *                            any other value) 'full'.
     *   'render'     => callable Optional callable(array $field): void that emits
     *                            the input. When absent the storage primitive's
     *                            native rendering is used.
     *   'sanitize'   => callable Optional callable(mixed $value): mixed.
     *   'validate'   => callable Optional callable(mixed $value, array $field): ?string
     *                            returning an error message or null when valid.
     *
     * @param string $id   Built-in primitive (UPPER_CASE) or namespaced slug.
     * @param array  $spec Type specification (see above).
     *
     * @throws InvalidArgumentException on an invalid id or spec.
     */
    public function register(string $id, array $spec): void
    {
        if (!self::isValidId($id)) {
            throw new InvalidArgumentException(
                'FieldTypeRegistry: invalid type id "' . $id . '"'
            );
        }

        if (empty($spec['label']) || !is_string($spec['label'])) {
            throw new InvalidArgumentException('FieldTypeRegistry: type "' . $id . '" needs a string label');
        }

        $storage = $spec['storage'] ?? (in_array($id, self::STORAGE_PRIMITIVES, true) ? $id : 'TEXT');
        if (!in_array($storage, self::STORAGE_PRIMITIVES, true)) {
            throw new InvalidArgumentException(
                'FieldTypeRegistry: type "' . $id . '" storage "' . $storage . '" is not a valid primitive'
            );
        }

        foreach (array('render', 'sanitize', 'validate') as $cb) {
            if (isset($spec[$cb]) && !is_callable($spec[$cb])) {
                throw new InvalidArgumentException(
                    'FieldTypeRegistry: type "' . $id . '" ' . $cb . ' must be callable'
                );
            }
        }

        $this->entries[$id] = array(
            'id'          => $id,
            'label'       => $spec['label'],
            'storage'     => $storage,
            'group'       => isset($spec['group']) && is_string($spec['group']) ? $spec['group'] : 'General',
            'icon'        => isset($spec['icon']) && is_string($spec['icon']) ? $spec['icon'] : '',
            'has_options' => !empty($spec['has_options']),
            'config'      => isset($spec['config']) && is_array($spec['config']) ? array_values($spec['config']) : array(),
            'input_type'  => isset($spec['input_type']) && is_string($spec['input_type']) ? $spec['input_type'] : '',
            'width'       => self::width($spec['width'] ?? null),
            'render'      => $spec['render'] ?? null,
            'sanitize'    => $spec['sanitize'] ?? null,
            'validate'    => $spec['validate'] ?? null,
        );
    }

    /**
     * A type's name in the admin's language, or its id when it is not registered. Core's names are
     * translated here, since they register before a language loads; a plugin translates its own.
     */
    public static function label(string $id): string
    {
        $label = self::getInstance()->get($id)['label'] ?? $id;
        $core  = array(
            'Text'          => __('Text'),
            'Number'        => __('Number'),
            'Text area'     => __('Text area'),
            'Dropdown'      => __('Dropdown'),
            'Radio buttons' => __('Radio buttons'),
            'Checkbox'      => __('Checkbox'),
            'URL'           => __('URL'),
            'Date'          => __('Date'),
            'Date range'    => __('Date range'),
            'Email'         => __('Email'),
            'Phone'         => __('Phone'),
            'Autocomplete'  => __('Autocomplete'),
        );

        return $core[$label] ?? $label;
    }

    /**
     * The storage primitive a type stores as, or the id itself when unregistered
     * but already a primitive, or 'TEXT' as a last resort.
     *
     * @param string $id
     *
     * @return string one of STORAGE_PRIMITIVES
     */
    public function storageOf(string $id): string
    {
        $spec = $this->get($id);
        if ($spec !== null) {
            return $spec['storage'];
        }

        return in_array($id, self::STORAGE_PRIMITIVES, true) ? $id : 'TEXT';
    }

    /**
     * Whether $id is a well-formed field type id (built-in primitive spelling or a
     * namespaced plugin slug).
     *
     * @param string $id
     *
     * @return bool
     */
    public static function isValidId(string $id): bool
    {
        return (bool) preg_match('/^[A-Z0-9_]{1,40}$/', $id)
            || (bool) preg_match('/^[a-z0-9_.-]{1,60}$/', $id);
    }
}

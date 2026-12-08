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

use mindstellar\location\PlaceField;

/**
 * The listing form's slot: its built-in fields and the rules core reads from them.
 * Each rule answers from the slot row, else from the old preferences a site saved before it.
 */
final class ListingSlot
{
    /** The old preferences the rules came from. Saving a rule still writes them, for plugins that read them. */
    public const OLD_KEYS = array(
        'enableField#f_price@items', 'item_price_required', 'enableField#images@items', 'item_photos_min',
        'item_required_location', 'item_place_style', 'item_place_from_list', 'item_contact_name_required',
    );

    /** Declare the listing slot once; later calls do nothing. */
    public static function declare(): void
    {
        $registry = FormSlotRegistry::getInstance();
        if ($registry->get('listing') !== null) {
            return;
        }
        $all      = FormSlotRegistry::WORDS;
        $locked   = array('modes' => array('required'), 'default' => 'required', 'words' => $all);
        $optional = array('modes' => array('optional', 'off'), 'default' => 'optional', 'words' => $all, 'width' => 'half');
        $anyMode  = array('modes' => FormSlotRegistry::MODES, 'default' => 'optional', 'words' => $all);
        $onOff    = static fn (array $rules): string => $rules['mode'] === 'off' ? '0' : '1';
        $required = static fn (array $rules): string => $rules['mode'] === 'required' ? '1' : '0';
        $levels   = array('country' => __('Country'), 'region' => __('Country and region'), 'city' => __('Country, region and city'));

        $registry->register('listing', array(
            'title'   => __('Listing basics'),
            'applies' => __('every category'),
            'note'    => __('Every listing has these fields. They cannot be removed. Drag to change their order within a group.'),
            'groups'  => array(
                'general'  => __('General information'),
                'location' => __('Listing location'),
                'contact'  => __('Your contact information'),
            ),
            'old'     => static fn (): array => self::oldRules(array_combine(self::OLD_KEYS, array_map(static fn (string $key): string => (string) osc_get_preference($key), self::OLD_KEYS))),
            'fields'  => array(
                array('name' => 'title', 'label' => __('Title'), 'group' => 'general') + $locked,
                array('name' => 'description', 'label' => __('Description'), 'group' => 'general', 'control' => 'textarea') + $locked,
                array(
                    'name'   => 'price',
                    'group'  => 'general',
                    'label'  => __('Price'),
                    'width'  => 'half',
                    'legacy' => static fn (array $rules): array => array('enableField#f_price@items' => $onOff($rules), 'item_price_required' => $required($rules)),
                ) + $anyMode,
                array(
                    'name'   => 'photos',
                    'group'  => 'general',
                    'label'  => __('Photos'),
                    'control' => 'file',
                    'words'  => array('label', 'help'),
                    'min'    => 1,
                    'sub'    => static fn (array $rules): string => $rules['mode'] === 'required' ? sprintf(__('at least %d'), $rules['min']) : '',
                    'legacy' => static fn (array $rules): array => array(
                        'enableField#images@items' => $onOff($rules),
                        'item_photos_min'          => $rules['mode'] === 'required' ? (string) $rules['min'] : '0',
                    ),
                ) + $anyMode,
                array(
                    'name'   => 'location',
                    'group'  => 'location',
                    'label'  => __('Location'),
                    'modes'  => array('required', 'optional'),
                    'levels' => $levels,
                    'place'  => true,
                    'sub'    => static fn (array $rules): string => $rules['mode'] === 'required' ? $levels[$rules['level']] : '',
                    'legacy' => static fn (array $rules): array => array(
                        'item_required_location' => $rules['mode'] === 'required' ? $rules['level'] : 'none',
                        'item_place_style'       => $rules['place_style'],
                        'item_place_from_list'   => $rules['from_list'],
                    ),
                ) + $anyMode,
                array('name' => 'city_area', 'label' => __('City area'), 'group' => 'location') + $optional,
                array('name' => 'address', 'label' => __('Address'), 'group' => 'location') + $optional,
                array(
                    'name'   => 'contact_name',
                    'group'  => 'contact',
                    'label'  => __('Name'),
                    'width'  => 'half',
                    'legacy' => static fn (array $rules): array => array('item_contact_name_required' => $required($rules)),
                ) + $anyMode,
                array('name' => 'contact_email', 'label' => __('E-mail'), 'group' => 'contact', 'width' => 'half') + $locked,
                array('name' => 'contact_phone', 'label' => __('Phone'), 'group' => 'contact', 'width' => 'half') + $anyMode,
            ),
        ));
    }

    /**
     * Each field's rules as the old preferences give them. A missing key reads as off or empty.
     *
     * @param array<string,string> $prefs old key => value
     *
     * @return array<string,array<string,mixed>> field => rules
     */
    public static function oldRules(array $prefs): array
    {
        $min   = min(100, max(0, (int) ($prefs['item_photos_min'] ?? 0)));
        $level = $prefs['item_required_location'] ?? '';

        return array(
            'price'        => array('mode' => empty($prefs['enableField#f_price@items']) ? 'off' : (empty($prefs['item_price_required']) ? 'optional' : 'required')),
            'photos'       => array('mode' => empty($prefs['enableField#images@items']) ? 'off' : ($min > 0 ? 'required' : 'optional')) + ($min > 0 ? array('min' => $min) : array()),
            'location'     => (in_array($level, array('country', 'region', 'city'), true) ? array('mode' => 'required', 'level' => $level) : array('mode' => 'optional'))
                + array('place_style' => PlaceField::style((string) ($prefs['item_place_style'] ?? '')), 'from_list' => empty($prefs['item_place_from_list']) ? '0' : '1'),
            'contact_name' => array('mode' => empty($prefs['item_contact_name_required']) ? 'optional' : 'required'),
        );
    }

    /**
     * What a listing field is set to, as FormSlotStore::rules() gives it.
     *
     * @return array<string,mixed>
     */
    public static function rules(string $field): array
    {
        self::declare();

        return (new FormSlotStore())->rules('listing', $field);
    }

    /** How a listing field is shown: 'required', 'optional' or 'off'. */
    public static function mode(string $field): string
    {
        self::declare();

        return (new FormSlotStore())->mode('listing', $field);
    }

    /** Whether the post form asks for a field at all. */
    public static function asked(string $field): bool
    {
        return self::mode($field) !== 'off';
    }

    /** Whether a listing must fill a field in. */
    public static function required(string $field): bool
    {
        return self::mode($field) === 'required';
    }

    /** Whether a saved listing keeps a contact name: one with an owner always does, else only when Name is asked. */
    public static function contactNameKept(bool $hasOwner): bool
    {
        return $hasOwner || self::asked('contact_name');
    }

    /** Whether a listing must give a contact name. One with an owner, or an edit that keeps its name, needs none. */
    public static function contactNameRequired(bool $hasOwner): bool
    {
        return !$hasOwner && self::required('contact_name');
    }
}

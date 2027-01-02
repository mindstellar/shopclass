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

namespace mindstellar\listing\form;

use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;
use mindstellar\location\PlaceField;

/**
 * The listing form: its built-in fields and the rules core reads from them.
 * Each rule answers from the saved row, else from the old preferences a site saved before it.
 */
final class ListingForm
{
    /** Declare the form once; later calls do nothing. Runs on init, or sooner when a rule is read. */
    public static function declare(): void
    {
        $registry = FormRegistry::getInstance();
        if ($registry->get('listing') !== null) {
            return;
        }
        $all      = FormRegistry::WORDS;
        $locked   = array('modes' => array('required'), 'default' => 'required', 'words' => $all);
        $optional = array('modes' => array('optional', 'off'), 'default' => 'optional', 'words' => $all, 'width' => 'half');
        $anyMode  = array('modes' => FormRegistry::MODES, 'default' => 'optional', 'words' => $all);
        $onOff    = static fn (array $rules): string => $rules['mode'] === 'off' ? '0' : '1';
        $required = static fn (array $rules): string => $rules['mode'] === 'required' ? '1' : '0';
        $levels   = array('country' => __('Country'), 'region' => __('Country and region'), 'city' => __('Country, region and city'));

        $registry->register('listing', array(
            'title'   => __('Listing basics'),
            'applies' => __('every category'),
            'note'    => __('Every listing has these fields. They cannot be removed. Drag to change their order within a group.')
                . ' ' . __('Drag a heading to move the whole group.'),
            'groups'  => array(
                'general'  => __('General information'),
                'location' => __('Listing location'),
                'contact'  => __('Your contact information'),
            ),
            'slot'    => array('name' => 'own_fields', 'label' => __('Your own fields'), 'group' => 'general', 'after' => 'description'),
            'old'     => self::oldRules(...),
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
                    'name'    => 'location',
                    'group'   => 'location',
                    'label'   => __('Location'),
                    'modes'   => array('required', 'optional'),
                    'levels'  => $levels,
                    'choices' => array('place_style' => PlaceField::STYLES, 'from_list' => array('0', '1')),
                    'sub'     => static fn (array $rules): string => $rules['mode'] === 'required' ? $levels[$rules['level']] : '',
                    'legacy'  => static fn (array $rules): array => array(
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
     * @return array<string,array<string,mixed>> field => rules
     */
    private static function oldRules(): array
    {
        $min   = min(FormSettings::MIN_LIMIT, max(0, (int) osc_get_preference('item_photos_min')));
        $level = osc_get_preference('item_required_location');

        return array(
            'price'        => array('mode' => !osc_get_preference('enableField#f_price@items') ? 'off' : (osc_get_preference('item_price_required') ? 'required' : 'optional')),
            'photos'       => array('mode' => !osc_get_preference('enableField#images@items') ? 'off' : ($min > 0 ? 'required' : 'optional')) + ($min > 0 ? array('min' => $min) : array()),
            'location'     => (in_array($level, array('country', 'region', 'city'), true) ? array('mode' => 'required', 'level' => $level) : array('mode' => 'optional'))
                + array('place_style' => osc_get_preference('item_place_style'), 'from_list' => osc_get_preference('item_place_from_list') ? '1' : '0'),
            'contact_name' => array('mode' => osc_get_preference('item_contact_name_required') ? 'required' : 'optional'),
        );
    }

    /**
     * What a listing field is set to, as FormSettings::rules() gives it.
     *
     * @return array<string,mixed>
     */
    public static function rules(string $field): array
    {
        self::declare();

        return (new FormSettings())->rules('listing', $field);
    }

    /** How a listing field is shown: 'required', 'optional' or 'off'. */
    public static function mode(string $field): string
    {
        self::declare();

        return (new FormSettings())->mode('listing', $field);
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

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

use ItemForm;
use mindstellar\currency\CurrencyService;
use mindstellar\fields\FieldTypeRegistry;
use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;

/**
 * Prints the listing post form's built-in fields with the words and rules an admin saved for them.
 */
final class ListingFormPrinter
{
    /**
     * A field's saved words in the visitor's language, each '' when none was saved.
     *
     * @return array{label:string,help:string,placeholder:string}
     */
    public static function words(string $name): array
    {
        return (new FormSettings())->words('listing', $name, osc_current_ui_locale());
    }

    /** The label of a field: the admin's word, else $default, else the declared label. */
    public static function label(string $name, string $default = ''): string
    {
        $saved = self::words($name)['label'];
        if ($saved !== '' || $default !== '') {
            return $saved !== '' ? $saved : $default;
        }

        return (string) (FormRegistry::getInstance()->field('listing', $name)['label'] ?? '');
    }

    /**
     * A control's attributes with the saved placeholder, and the saved help to print under it.
     *
     * @param array<string,mixed> $attributes
     *
     * @return array{0:array<string,mixed>,1:string}
     */
    public static function withWords(string $name, array $attributes): array
    {
        $words = self::words($name);
        if ($words['placeholder'] !== '') {
            $attributes['placeholder'] = $words['placeholder'];
        }

        return array($attributes, $words['help']);
    }

    /**
     * The currencies the price field offers, CurrencyService::offeredFor() the listing's own.
     *
     * @param array<string,mixed>|null $item the listing being edited, null for a new one
     *
     * @return array<int,array<string,mixed>>
     */
    public static function currencies(?array $item): array
    {
        $own = trim((string) ($item['fk_c_currency_code'] ?? ''));

        return array_values(CurrencyService::make()->offeredFor($own === '' ? null : $own));
    }

    /** Whether the post form shows a field: declared and not Off. */
    public static function shown(string $name): bool
    {
        return FormRegistry::getInstance()->field('listing', $name) !== null && ListingForm::asked($name);
    }

    /**
     * Print one field: its label, a Required mark when it is Required, and the control with the
     * admin's help and any error. Prints nothing when it is Off.
     *
     * @param array<string,mixed> $args class, label_class, req_class, hint_class, item (the row being edited)
     */
    public static function field(string $name, array $args = array()): void
    {
        if (!self::shown($name)) {
            return;
        }
        $item  = is_array($args['item'] ?? null) ? $args['item'] : null;
        $esc   = static fn (string $key): string => osc_esc_html((string) ($args[$key] ?? ''));
        $rules = ListingForm::rules($name);
        $own   = osc_esc_html(FieldTypeRegistry::wrapperClass($rules['width'], $rules['class']));

        if ($name === 'location') {
            // The place field prints its own wrapper, label and parts, so the theme's class goes on those.
            echo '<div class="oe-item-field oe-item-field--location ' . $own . '">';
            osc_place_field(array_filter(array(
                'item'       => $item,
                'class'      => $args['class'] ?? '',
                'part_class' => $args['class'] ?? '',
                'hint_class' => $args['hint_class'] ?? '',
                'req_class'  => $args['req_class'] ?? '',
            )));
            echo '</div>';

            return;
        }

        $locale = osc_is_edit_page() ? osc_item_content_locale() : osc_current_user_locale();
        $for    = match ($name) {
            'title', 'description' => ItemForm::locale_field_id($name, $locale),
            'price'                => 'price',
            'contact_name'         => 'contactName',
            'contact_email'        => 'contactEmail',
            'contact_phone'        => 'contactPhone',
            'city_area'            => 'cityArea',
            'address'              => 'address',
            default                => null,
        };
        $label = osc_esc_html(self::label($name));
        $mark  = $rules['mode'] === 'required'
            ? '<span class="' . trim('oe-item-field__req ' . $esc('req_class')) . '" aria-hidden="true">*</span><span class="oe-sr-only"> ' . osc_esc_html(__('Required')) . '</span>'
            : '';
        $class = trim('oe-item-field__label ' . $esc('label_class'));

        echo '<div class="' . trim('oe-item-field oe-item-field--' . $name . ' ' . $own . ' ' . $esc('class')) . '">';
        echo $for === null
            ? '<p class="' . $class . '">' . $label . $mark . '</p>'
            : '<label class="' . $class . '" for="' . osc_esc_html($for) . '">' . $label . $mark . '</label>';
        switch ($name) {
            case 'title':
                ItemForm::title_input('title', $locale, osc_item_title($locale));
                break;
            case 'description':
                ItemForm::description_textarea('description', $locale, osc_esc_html(osc_item_description($locale)));
                break;
            case 'price':
                ItemForm::price_input_text($item);
                $currencies = self::currencies($item ?? (is_array(osc_item()) ? osc_item() : null));
                if (count($currencies) > 1) {
                    echo '<label class="oe-sr-only" for="currency">' . osc_esc_html(__('Currency')) . '</label>';
                }
                ItemForm::currency_select($currencies, $item);
                break;
            case 'photos':
                ItemForm::ajax_photos();
                break;
            case 'contact_name':
                ItemForm::contact_name_text($item);
                break;
            case 'contact_email':
                ItemForm::contact_email_text($item);
                echo '<label class="oe-item-field__check" for="showEmail">';
                ItemForm::show_email_checkbox($item);
                echo ' ' . osc_esc_html(__('Show the e-mail address on the listing')) . '</label>';
                break;
            case 'contact_phone':
                ItemForm::contact_phone_text($item);
                break;
            case 'city_area':
                ItemForm::city_area_text($item ?? ItemForm::location_record());
                break;
            case 'address':
                ItemForm::address_text($item ?? ItemForm::location_record());
                break;
        }
        echo '</div>';
    }

    /**
     * Print the whole form: each group in a fieldset with its legend, the fields in the admin's order.
     * A group with nothing to show prints nothing; a signed-in poster is not asked for name and e-mail.
     * Custom and plugin fields print once, where the admin put them; at the edge of a group whose heading
     * does not suit them they print outside its fieldset.
     *
     * @param array<string,mixed> $args As for field()
     */
    public static function fields(array $args = array()): void
    {
        $loggedIn = osc_is_web_user_logged_in();
        $shown    = static fn (string $name): bool => self::shown($name) && !($loggedIn && in_array($name, array('contact_name', 'contact_email'), true));
        $spec     = FormRegistry::getInstance()->get('listing') ?? array();
        $labels   = $spec['groups'] ?? array();
        $slot     = $spec['slot'] ?? array('name' => '', 'group' => '');
        foreach ((new FormSettings())->layout('listing') as $group => $names) {
            $names = array_values(array_filter($names, static fn (string $name): bool => $name === $slot['name'] || $shown($name)));
            $alone = $group !== $slot['group'] || $names === array($slot['name']);
            if ($alone && ($names[0] ?? '') === $slot['name']) {
                self::ownFields();
                array_shift($names);
            }
            if ($names === array()) {
                continue;
            }
            $last = $alone && end($names) === $slot['name'];
            if ($last) {
                array_pop($names);
            }
            echo '<fieldset class="oe-item-form__group oe-item-form__group--' . osc_esc_html($group) . '">'
                . '<legend class="oe-item-form__legend">' . osc_esc_html((string) ($labels[$group] ?? '')) . '</legend>';
            foreach ($names as $name) {
                if ($name === $slot['name']) {
                    osc_is_edit_page() ? ItemForm::plugin_edit_item() : ItemForm::plugin_post_item();
                } else {
                    self::field($name, $args);
                }
            }
            echo '</fieldset>';
            if ($last) {
                self::ownFields();
            }
        }
    }

    /** The custom and plugin fields as a block between two groups. */
    private static function ownFields(): void
    {
        echo '<div class="oe-item-form__own">';
        osc_is_edit_page() ? ItemForm::plugin_edit_item() : ItemForm::plugin_post_item();
        echo '</div>';
    }
}

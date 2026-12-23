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

namespace mindstellar\admin\form;

use mindstellar\admin\ui\FormSpec;
use mindstellar\base\SettingsScreen;
use mindstellar\form\FormSettings;
use mindstellar\listing\form\ListingForm;
use mindstellar\seo\ListingTypeMap;
use mindstellar\seo\ListingTypes;
use mindstellar\seo\PageGraph;

/**
 * The listing settings screen (Listings > Settings).
 *
 * 'moderate_items' holds -1 while moderation is off and otherwise the number of validated
 * listings a user needs, so the switch stores the number box beside it.
 */
final class ItemSettingsScreen extends SettingsScreen
{
    public const PAGE_ID = 'core.settings_items';
    protected const ACTION    = 'settings_post';
    protected const FORM_NAME = 'items_form';

    /** What 'moderate_items' holds while moderation is switched off. */
    public const MODERATION_OFF = -1;

    protected static function declareFields(): void
    {
        $moderated = osc_moderate_items();
        $photosMin = ListingForm::rules('photos')['min'];

        $form = CoreSettings::page(self::PAGE_ID, osc_mode_text(__('Listing Settings'), __('Product Settings')))
            // The two lengths are one rule with its own wording, checked together, and the
            // photo minimum cannot pass the photo limit.
            ->onValidate(static function (array $values) {
                $errors = \ItemActions::lengthSettingErrors(
                    $values['max_chars_per_title'] ?? '',
                    $values['max_chars_per_description'] ?? ''
                );

                $errors = array_values(array_filter(explode(PHP_EOL, $errors)));
                $max    = (int) ($values['numImages@items'] ?? 0);
                $min    = (int) ($values['photos_min'] ?? 0);
                if ($max > 0 && $min > $max) {
                    $errors[] = sprintf(osc_mode_text(__('At least %1$d photos is more than the %2$d images a listing can have.'), __('At least %1$d photos is more than the %2$d images a product can have.')), $min, $max);
                }

                return $errors;
            })
            ->onAfterSave(static function (array $values) {
                if (isset($values['photos_min'])) {
                    (new FormSettings())->saveRules('listing', 'photos', array('min' => (int) $values['photos_min']));
                }
            })
            ->group(osc_mode_text(__('Listing Settings'), __('Product Settings')));

        // A shop has no poster sign-up or e-mail confirmation; leaving the fields out keeps their stored values.
        $shop = osc_is_shop_mode();
        self::rowOpen($form, 'settings', __('Settings'));
        if (!$shop) {
            $form->checkbox('reg_user_post', osc_mode_text(__('Only signed-in users can post listings'), __('Only signed-in users can post products')))
                ->set('row', false);
        }
        $form
            ->number('items_wait_time', __('Wait time'), __('0 means no wait.'))
                ->set('row', false)
                ->prefix(__('Wait'))
                ->suffix(osc_mode_text(__('seconds between two listings from one user'), __('seconds between two products from one user')))
                ->clampMin(0)
                ->default(0)
            ->checkbox('moderate_admin_post', osc_mode_text(__('Hold new listings for admin moderation'), __('Hold new products for admin moderation')))
                ->set('row', false)
            ->checkbox('moderate_admin_edit', osc_mode_text(__('Hold edited listings for admin moderation'), __('Hold edited products for admin moderation')))
                ->set('row', false);
        if (!$shop) {
            self::emailConfirmation($form, $moderated);
        }
        // Shown by the page script only while a moderation switch above is on.
        $form
            ->custom('approved_mail_open', static function () {
                echo '<div class="item-approved-mail">';
            })
                ->set('row', false)
            ->checkbox('notify_item_approved', osc_mode_text(__('E-mail the owner when a listing is approved'), __('E-mail the owner when a product is approved')))
                ->set('row', false)
                ->default(true)
            ->custom('approved_mail_close', static function () {
                echo '</div>';
            })
                ->set('row', false);
        $form
            ->checkbox(
                'enabled_recaptcha_items',
                osc_mode_text(__('Require a CAPTCHA to add or edit a listing'), __('Require a CAPTCHA to add or edit a product')),
                sprintf(__('Needs a CAPTCHA provider configured under %s; otherwise no challenge is shown.'), osc_admin_captcha_settings_path())
            )
                ->set('row', false);
        self::rowClose($form, 'settings');

        self::rowOpen($form, 'contact', __('Contact publisher'));
        $form
            ->checkbox('reg_user_can_contact', __('Only allow registered users to contact publisher'))
                ->set('row', false)
            ->checkbox('item_attachment', __('Allow attached files in contact publisher form'))
                ->set('row', false);
        self::rowClose($form, 'contact');

        self::rowOpen($form, 'share', osc_mode_text(__('Share listing'), __('Share product')));
        $form
            ->checkbox(
                'enable_send_friend',
                __('Enable the "send to a friend" form'),
                __('Off by default: it can be abused to send spam.')
            )
                ->set('row', false)
            ->checkbox('reg_user_can_send_friend', osc_mode_text(__('Only allow registered users to share listings'), __('Only allow registered users to share products')))
                ->set('row', false)
                // Never saved reads as on: only an explicit '0' turns it off.
                ->default(true);
        self::rowClose($form, 'share');

        self::rowOpen($form, 'notify', __('Notifications'));
        $form
            ->checkbox('notify_contact_item', __('Send admin a copy of the "contact publisher" email'))
                ->set('row', false)
            ->checkbox('notify_contact_friends', osc_mode_text(__('Send admin a copy of the "share listing" email'), __('Send admin a copy of the "share product" email')))
                ->set('row', false);
        self::rowClose($form, 'notify');
        $form
            ->custom('notify_pointer', static function () {
                MainSettingsScreen::mailPointer();
            })
                ->set('row', false);

        $form
            ->number(
                'warn_expiration',
                __('Warn about expiration'),
                osc_mode_text(__('Emails the seller this many days before the listing expires. 0 sends none.'), __('Emails the seller this many days before the product expires. 0 sends none.'))
            )
                ->suffix(__('days'))
                ->clampMin(0)
                ->default(0)
            ->number(
                'search_count_cap',
                __('Search count limit'),
                osc_mode_text(__('Above this number, search shows the limit with a + sign, which is faster on big sites. 0 counts every listing.'), __('Above this number, search shows the limit with a + sign, which is faster on big sites. 0 counts every product.'))
            )
                ->suffix(__('matches'))
                ->set('min', 0)
                ->set('max', \Search::COUNT_CAP_MAX)
                ->sanitize(static fn ($value): int => max(0, min(\Search::COUNT_CAP_MAX, (int)$value)))
                ->default(0)
            // The browser gets the range; the page rule above reports it in its own words.
            ->number('max_chars_per_title', __('Title length'), sprintf(__('Titles can be 1 to %d characters.'), \Item::TITLE_WIDTH))
                ->column('title_character_length')
                ->suffix(__('characters'))
                ->attrs(array('min' => '1', 'max' => (string)\Item::TITLE_WIDTH))
                ->writeOnly()
                ->default(osc_max_characters_per_title())
            ->number(
                'max_chars_per_description',
                __('Description length'),
                sprintf(__('Descriptions can be 1 to %d characters.'), \ItemActions::DESCRIPTION_MAX)
            )
                ->column('description_character_length')
                ->suffix(__('characters'))
                ->attrs(array('min' => '1', 'max' => (string)\ItemActions::DESCRIPTION_MAX))
                ->writeOnly()
                ->default(osc_max_characters_per_description())
            ->checkbox('tinymce', __('Enable TinyMCE on frontend'))
                ->rowLabel(__('Rich edit'))
                ->column('tinymce_frontend');

        $types = ListingTypes::forRequest()->options();
        $form
            ->select(
                'listing_type_default',
                osc_mode_text(__('What a listing is, for search engines'), __('What a product is, for search engines')),
                $types,
                osc_mode_text(__('Used for every category that does not pick its own. Set a category in Listings > Categories.'), __('Used for every category that does not pick its own. Set a category in Products > Categories.'))
            )
                ->default(ListingTypeMap::FALLBACK)
                ->sanitize(static fn ($value): string => isset($types[(string) $value]) ? (string) $value : ListingTypeMap::FALLBACK);
        self::rowOpen($form, 'search_engines', __('Search engines'));
        $form
            ->checkbox(PageGraph::SOCIAL_PREFERENCE, __('Print share tags (Open Graph, Twitter)'), __('Turn off when your theme or a plugin prints its own.'))
                ->set('row', false)
                ->default(true)
            ->checkbox(PageGraph::JSONLD_PREFERENCE, __('Print structured data (JSON-LD)'), __('Turn off when your theme or a plugin prints its own.'))
                ->set('row', false)
                ->default(true)
            ->checkbox(
                PageGraph::CONTACT_PREFERENCE,
                osc_mode_text(__('Add the street, map point and phone of a listing to its structured data'), __('Add the street, map point and phone of a product to its structured data')),
                __('Off by default. The phone is still left out when visitors cannot see it.')
            )
                ->set('row', false);
        self::rowClose($form, 'search_engines');

        $form->custom('required_fields', static function () {
            osc_admin_form_row_open(__('Required fields'));
            printf(
                '<p class="help-box">%s</p>',
                sprintf(
                    __('Whether price, photos, location and the contact details are required, optional or off, and how the Location field asks for a place, is now set per field in %s.'),
                    '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=cfields') . '">' . osc_esc_html(__('Forms → Manage forms')) . '</a>'
                )
            );
            osc_admin_form_row_close();
        })
            ->set('row', false);

        self::rowOpen($form, 'photos', __('Photos'));
        $form
            ->number('photos_min', __('Minimum photos'), __('Used when Photos is set to Required in Forms → Manage forms.'))
                ->set('row', false)
                ->prefix(__('At least'))
                ->suffix(__('photos'))
                ->clampMin(1)
                ->set('max', FormSettings::MIN_LIMIT)
                ->persist(false)
                ->writeOnly()
                ->default($photosMin)
            ->number(
                'numImages@items',
                osc_mode_text(__('Images per listing'), __('Images per product')),
                __('0 means no limit.')
            )
                ->set('row', false)
                ->prefix(__('Attach'))
                ->suffix(osc_mode_text(__('images per listing'), __('images per product')))
                ->clampMin(0)
                ->default(0);
        self::rowClose($form, 'photos');

        $form->register();
    }

    /**
     * The e-mail confirmation switch and the count of listings a poster confirms before trusted.
     */
    private static function emailConfirmation(FormSpec $form, int $moderated): void
    {
        $form
            ->checkbox('moderate_items', osc_mode_text(__('Posters confirm new listings by e-mail'), __('Posters confirm new products by e-mail')))
                ->set('row', false)
                ->persist(static function ($value, array $values) {
                    return $value ? (string)($values['num_moderate_items'] ?? 0) : (string)self::MODERATION_OFF;
                })
                // Stored as a count, not a tick, so the control cannot read it back.
                ->writeOnly()
                ->default($moderated !== self::MODERATION_OFF)
            ->custom('moderated_open', static function () {
                echo '<div class="num-moderated-items">';
            })
                ->set('row', false)
            ->number(
                'num_moderate_items',
                osc_mode_text(__('Number of moderated listings'), __('Number of moderated products')),
                osc_mode_text(__('0 means every listing needs validation.'), __('0 means every product needs validation.'))
            )
                ->set('row', false)
                ->prefix(__('After'))
                ->suffix(osc_mode_text(__("validated listings the user doesn't need to validate the listings any more"), __("validated products the user doesn't need to validate the products any more")))
                ->clampMin(0)
                // Not stored: it is the value the switch above stores.
                ->persist(false)
                ->default($moderated === self::MODERATION_OFF ? 0 : $moderated)
            ->checkbox('logged_user_item_validation', __('Signed-in posters skip the e-mail confirmation'))
                ->set('row', false)
            ->custom('moderated_close', static function () {
                echo '</div>';
            })
                ->set('row', false);
    }

    /**
     * What the view needs to draw the form. It posts to the listings controller.
     *
     * @param array<string,mixed>|null $values values a rejected save is handing back
     *
     * @return array<string,mixed>
     */
    public static function formVars(?array $values = null): array
    {
        $vars          = parent::formVars($values);
        $vars['route'] = array('page' => 'items', 'action' => self::ACTION);

        return $vars;
    }

    /**
     * Open one labelled row that several controls share.
     */
    private static function rowOpen(FormSpec $form, string $key, string $label): void
    {
        $form
            ->custom($key . '_row_open', static function () use ($label) {
                osc_admin_form_row_open($label);
            })
                ->set('row', false);
    }

    /**
     * Close the row rowOpen() opened.
     */
    private static function rowClose(FormSpec $form, string $key): void
    {
        $form
            ->custom($key . '_row_close', static function () {
                osc_admin_form_row_close();
            })
                ->set('row', false);
    }
}

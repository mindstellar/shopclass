<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Helper Items - returns object from the static class (View)
 *
 * @package    Shopclass
 * @subpackage Helpers
 * @author     Shopclass
 */

////////////////////////////////////////////////////////////////
// FUNCTIONS THAT RETURNS OBJECT FROM THE STATIC CLASS (VIEW) //
////////////////////////////////////////////////////////////////

/**
 * Gets current item array from view
 *
 * @return array<string,mixed>|null
 */
function osc_item()
{
    if (View::getInstance()->_exists('item')) {
        $item = View::getInstance()->_get('item');
    } else {
        $item = null;
    }

    return $item;
}

/**
 * Gets comment array form view
 *
 * @return array<string,mixed>|string Empty string when there is none
 */
function osc_comment()
{
    if (View::getInstance()->_exists('comments')) {
        $comment = View::getInstance()->_current('comments');
    } else {
        $comment = View::getInstance()->_get('comment');
    }

    return $comment;
}

/**
 * Gets resource array from view
 *
 * @return array<string,mixed>|string Empty string when there is none
 */
function osc_resource()
{
    if (View::getInstance()->_exists('resources')) {
        $resource = View::getInstance()->_current('resources');
    } else {
        $resource = View::getInstance()->_get('resource');
    }

    return $resource;
}

/**
 * Gets a specific field from current item
 *
 * @param string $field
 * @param string $locale
 *
 * @return mixed Empty string when the field is not set
 */
function osc_item_field($field, $locale = '')
{
    return osc_field(osc_item(), $field, $locale);
}

/**
 * Gets a specific field from current comment
 *
 * @param string $field
 * @param string $locale
 *
 * @return mixed Empty string when the field is not set
 */
function osc_comment_field($field, $locale = '')
{
    return osc_field(osc_comment(), $field, $locale);
}

/**
 * Gets a specific field from current resource
 *
 * @param string $field
 * @param string $locale
 *
 * @return mixed Empty string when the field is not set
 */
function osc_resource_field($field, $locale = '')
{
    return osc_field(osc_resource(), $field, $locale);
}

/////////////////////////////////////////////////
// END FUNCTIONS THAT RETURNS OBJECT FROM VIEW //
/////////////////////////////////////////////////

///////////////////////
// HELPERS FOR ITEMS //
///////////////////////

/**
 * Gets id from current item
 *
 * @return int
 */
function osc_item_id()
{
    return (int)osc_item_field('pk_i_id');
}

/**
 * Gets user id from current item
 *
 * @return int
 */
function osc_item_user_id()
{
    return (int)osc_item_field('fk_i_user_id');
}

/**
 * Whether the contact form on the current item starts an on-site conversation instead of an e-mail.
 * A shop-mode buyer has no inbox, so they keep the e-mail form.
 *
 * @return bool
 */
function osc_item_uses_messaging(): bool
{
    if (!osc_messaging_enabled() || !osc_is_web_user_logged_in() || osc_is_shopper()) {
        return false;
    }
    $sellerId = osc_item_user_id();

    return $sellerId > 0 && $sellerId !== osc_logged_user_id();
}

/**
 * Prints core's contact form for the current item: the e-mail form, or only the message field when
 * the item uses on-site messaging. Fires item_contact_form with the item id before the button.
 *
 * @param array<string, mixed> $args options of gui/parts/contact-form.php to change, such as
 *                                   prefix (the field id prefix) or hint
 *
 * @return void
 */
function osc_item_contact_form(array $args = array()): void
{
    $contactForm = array_merge(array(
        'hidden'     => array('page' => 'item', 'action' => 'contact_post', 'id' => (int) osc_item_id()),
        'prefix'     => 'oe-your',
        'hint'       => _m('The seller replies to this address.'),
        'phone'      => true,
        'attachment' => (bool) osc_item_attachment(),
        'captcha'    => 'contact_seller',
        'hooks'      => static function () {
            osc_run_hook('item_contact_form', osc_item_id());
        },
        'messaging'  => osc_item_uses_messaging(),
    ), $args);
    require_once dirname(__DIR__) . '/gui/page-fn.php';
    require dirname(__DIR__) . '/gui/parts/contact-form.php';
}

/**
 * Gets description from current item, if $locale is unspecified $locale is current user locale
 *
 * @param string $locale
 *
 * @return string $desc
 */
function osc_item_description($locale = '')
{
    if ($locale == '') {
        $locale = osc_current_user_locale();
    }
    $desc = osc_item_field('s_description', $locale);
    if ($desc == '') {
        $desc = osc_item_field('s_description', osc_language());
        if ($desc == '') {
            $aLocales = osc_get_locales();
            foreach ($aLocales as $locale) {
                $desc = osc_item_field('s_description', @$locale['pk_c_code']);
                if ($desc != '') {
                    break;
                }
            }
        }
    }

    return (string)$desc;
}

/**
 * Gets title from current item, if $locale is unspecified $locale is current user locale
 *
 * @param string $locale
 *
 * @return string
 */
function osc_item_title($locale = '')
{
    if ($locale == '') {
        $locale = osc_current_user_locale();
    }
    $title = osc_item_field('s_title', $locale);
    if ($title == '') {
        $title = osc_item_field('s_title', osc_language());
        if ($title == '') {
            $aLocales = osc_get_locales();
            foreach ($aLocales as $locale2) {
                $title = osc_item_field('s_title', @$locale2['pk_c_code']);
                if ($title) {
                    break;
                }
            }
        }
    }

    return (string)$title;
}

/**
 * The locale the current item's title and description actually resolve to.
 *
 * osc_item_title() falls back — the visitor's locale, then the site default, then
 * any locale that has text — so on a multilingual site an edit form could show one
 * language's text in a field named for another. Saving then wrote that text back
 * under the visitor's locale and left the original in place, so every edit from a
 * different language added another untranslated copy. Posting under the locale the
 * text came from keeps an edit an edit.
 *
 * Falls back to the visitor's locale when the item has no text at all, which is the
 * right locale for content being written for the first time.
 *
 * @return string
 */
function osc_item_content_locale()
{
    $item    = osc_item();
    $locales = isset($item['locale']) && is_array($item['locale']) ? $item['locale'] : array();
    $current = osc_current_user_locale();

    // Read the item's own locale map rather than osc_item_field(), which falls back
    // to any locale that has text and so never reports one as missing.
    if (isset($locales[$current]['s_title']) && $locales[$current]['s_title'] != '') {
        return $current;
    }

    $default = osc_language();
    if (isset($locales[$default]['s_title']) && $locales[$default]['s_title'] != '') {
        return $default;
    }

    foreach ($locales as $code => $data) {
        if (isset($data['s_title']) && $data['s_title'] != '') {
            return (string)$code;
        }
    }

    return $current;
}

/**
 * Gets category from current item
 *
 * @param string $locale
 *
 * @return string
 */
function osc_item_category($locale = '')
{
    if (osc_item_field('s_category_name')) {
        return (string)osc_item_field('s_category_name');
    }
    if (!View::getInstance()->_exists('item_category')) {
        View::getInstance()->_exportVariableToView(
            'item_category',
            Category::getInstance()->findByPrimaryKey(osc_item_category_id(), $locale)
        );
    }
    $category = View::getInstance()->_get('item_category');

    return (string)osc_field($category, 's_name', $locale);
}

/**
 * Gets category description from current item, if $locale is unspecified $locale is current user locale
 *
 * @param string $locale
 *
 * @return string
 */
function osc_item_category_description($locale = '')
{
    if (!View::getInstance()->_exists('item_category')) {
        View::getInstance()->_exportVariableToView(
            'item_category',
            Category::getInstance()->findByPrimaryKey(osc_item_category_id(), $locale)
        );
    }
    $category = View::getInstance()->_get('item_category');

    return osc_field($category, 's_description', $locale);
}

/**
 * Gets category id of current item
 *
 * @return int
 */
function osc_item_category_id()
{
    return (int)osc_item_field('fk_i_category_id');
}

/**
 * Checks to see if the price is enabled for this category.
 *
 * @param int|null $catId Defaults to the current item's category
 *
 * @return bool
 */
function osc_item_category_price_enabled($catId = null)
{
    if ($catId == null) {
        $category = Category::getInstance()->findByPrimaryKey(osc_item_category_id());
    } else {
        $category = Category::getInstance()->findByPrimaryKey($catId);
    }

    return $category['b_price_enabled'] == 1;
}

/**
 * Gets publication date of current item
 *
 * @return string
 */
function osc_item_pub_date()
{
    return (string)osc_item_field('dt_pub_date');
}

/**
 * Gets modification date of current item
 *
 * @return string
 */
function osc_item_mod_date()
{
    return (string)osc_item_field('dt_mod_date');
}

/**
 * Gets date expiration of current item
 *
 * @return string
 */
function osc_item_dt_expiration()
{
    return (string)osc_item_field('dt_expiration');
}

/**
 * Gets price of current item
 *
 * @return float|null Null when the listing carries no price
 */
function osc_item_price()
{
    if (osc_item_field('i_price') == '') {
        return null;
    }

    return (float)osc_item_field('i_price');
}

/**
 * Gets formatted price of current item
 *
 * @return string
 */
function osc_item_formatted_price()
{
    return (string)osc_format_price(osc_item_price());
}

/**
 * Price of the current item as its product shows it in shop mode: the lowest variant price, with
 * "From" when the variants differ, or the price of the one variant named. A variant without a price
 * of its own takes the listing's. With no variants or outside shop mode it is the listing price.
 *
 * @param int|null $variantId a variant of this listing, e.g. the one a price alert follows
 *
 * @return string
 */
function osc_item_formatted_variant_price(?int $variantId = null): string
{
    $variants = osc_is_shop_mode() ? \mindstellar\listing\VariantStore::ofItem((int) osc_item_id()) : array();
    $base     = osc_item_price();
    $prices   = array();
    foreach ($variants as $variant) {
        $price = $variant['i_price'] !== null ? (float) $variant['i_price'] : $base;
        if ($variantId !== null && (int) $variant['pk_i_id'] === $variantId) {
            return (string) osc_format_price($price);
        }
        if ($price !== null && $price > 0) {
            $prices[] = $price;
        }
    }
    if ($prices === array()) {
        return osc_item_formatted_price();
    }
    $text = (string) osc_format_price(min($prices));

    return max($prices) > min($prices) ? sprintf(_m('From %s'), $text) : $text;
}

/**
 * @DEPRECATED: incorrect spelling of "formatted." Kept for legacy purposes
 *
 * Calls osc_item_formatted_price
 *
 * @return string
 */
function osc_item_formated_price()
{
    return osc_item_formatted_price();
}

/**
 * Gets currency of current item
 *
 * @return string
 */
function osc_item_currency()
{
    return (string)osc_item_field('fk_c_currency_code');
}

/**
 * Gets currency symbol of an item
 *
 * @return string
 * @since 3.0
 */
function osc_item_currency_symbol()
{
    $aCurrency = Currency::getInstance()->findByPrimaryKey(osc_item_currency());

    // findByPrimaryKey() returns false for a listing with no currency (e.g. "Check
    // with seller"); indexing into that is a PHP 8 warning, so guard it.
    return is_array($aCurrency) ? $aCurrency['s_description'] : '';
}

/**
 * Gets contact name of current item
 *
 * @return string
 */
function osc_item_contact_name()
{
    return (string)osc_item_field('s_contact_name');
}

/**
 * Gets contact email of current item
 *
 * @return string
 */
function osc_item_contact_email()
{
    return (string)osc_item_field('s_contact_email');
}

/**
 * Gets contact phone of current item
 *
 * @return string
 */
function osc_item_contact_phone()
{
    return (string)osc_item_field('s_contact_phone');
}

/**
 * Gets country name of current item
 *
 * @return string
 */
function osc_item_country()
{
    return (string)osc_item_field('s_country');
}

/**
 * Gets country code of current item
 * Country code are two letters like US, ES, ...
 *
 * @return string
 */
function osc_item_country_code()
{
    return (string)osc_item_field('fk_c_country_code');
}

/**
 * Gets region of current item
 *
 * @return string
 */
function osc_item_region()
{
    return (string)osc_item_field('s_region');
}

/**
 * Gets region id of current item
 *
 * @return string
 */
function osc_item_region_id()
{
    return (string)osc_item_field('fk_i_region_id');
}

/**
 * Gets city of current item
 *
 * @return string
 */
function osc_item_city()
{
    return (string)osc_item_field('s_city');
}

/**
 * Gets city of current item
 *
 * @return string
 */
function osc_item_city_id()
{
    return (string)osc_item_field('fk_i_city_id');
}

/**
 * Gets city area of current item
 *
 * @return string
 */
function osc_item_city_area()
{
    return (string)osc_item_field('s_city_area');
}

/**
 * Gets city area of current item
 *
 * @return string
 */
function osc_item_city_area_id()
{
    return (string)osc_item_field('fk_i_city_area_id');
}

/**
 * Gets address of current item
 *
 * @return string
 */
function osc_item_address()
{
    return (string)osc_item_field('s_address');
}

/**
 * Gets true if can show email user at frontend, else return false
 *
 * @return boolean
 */
function osc_item_show_email()
{
    return (bool)osc_item_field('b_show_email');
}

/**
 * Gets zip code of current item
 *
 * @return string
 */
function osc_item_zip()
{
    return (string)osc_item_field('s_zip');
}

/**
 * How far the current listing is from the search's point, as a whole number in the site's
 * unit, or null outside a distance search.
 *
 * @return int|null
 */
function osc_item_distance()
{
    $km = osc_item_field('distance');
    if (!is_numeric($km)) {
        return null;
    }

    return (int) round(\mindstellar\search\Distance::fromKm((float) $km, osc_distance_unit()));
}

/**
 * Gets latitude of current item
 *
 * @return float
 */
function osc_item_latitude()
{
    return (float)osc_item_field('d_coord_lat');
}

/**
 * Gets longitude of current item
 *
 * @return float
 */
function osc_item_longitude()
{
    return (float)osc_item_field('d_coord_long');
}

/**
 * Gets IP of current item
 *
 * @return string
 */
function osc_item_ip()
{
    return osc_item_field('s_ip');
}

/**
 * Gets true if current item is marked premium, else return false
 *
 * @return boolean
 */
function osc_item_is_premium()
{
    if (osc_item_field('b_premium')) {
        return true;
    }

    return false;
}

/**
 * return number of views of current item
 *
 * @param bool $viewAll True to read the stats table instead of the loaded row
 *
 * @return int|string|null
 */
function osc_item_views($viewAll = false)
{
    $item = osc_item();
    if ($viewAll) {
        return ItemStats::getInstance()->getViews(osc_item_id());
    }

    if (isset($item['i_num_views'])) {
        return (int)osc_item_field('i_num_views');
    }

    return ItemStats::getInstance()->getViews(osc_item_id());
}

/**
 * How many user wishlists hold a listing; the current item by default. The loaded item row
 * already carries the count, so a loop over search results costs no query.
 *
 * @param int|null $itemId
 *
 * @return int
 */
function osc_item_saved_count(?int $itemId = null): int
{
    $item = osc_item();
    if (($itemId === null || $itemId === osc_item_id()) && isset($item['i_num_saved'])) {
        return (int) $item['i_num_saved'];
    }
    $itemId ??= osc_item_id();
    if ($itemId <= 0) {
        return 0;
    }

    try {
        return (new \mindstellar\listing\WishlistService())->savedCount($itemId);
    } catch (\mindstellar\database\DbException $e) {
        return 0;
    }
}

/**
 * Return true if item is expired, else return false
 *
 * @return boolean
 */
function osc_item_is_expired()
{
    if (osc_item_is_premium()) {
        return false;
    }

    return osc_isExpired(osc_item_dt_expiration());
}

/**
 * Whether the current item is held, waiting for its owner to pay before it goes live.
 *
 * @return boolean
 */
function osc_item_is_unpaid()
{
    return \mindstellar\listing\ListingStatus::isHeld((array) osc_item());
}

/**
 * The pay step of the current item when it is held and the viewer owns it, else ''.
 * Themes show a Pay button beside the owner's Edit and Delete with it.
 *
 * @return string
 */
function osc_item_pay_url(): string
{
    $item  = (array) osc_item();
    $owner = (int) ($item['fk_i_user_id'] ?? 0);
    if ($owner <= 0 || $owner !== (int) osc_logged_user_id() || !\mindstellar\listing\ListingStatus::isHeld($item)) {
        return '';
    }

    return osc_billing_publish_url((int) $item['pk_i_id']);
}

/**
 * Marks a held listing in the seller's own list, with the date it is deleted unless paid.
 *
 * @param array<string,mixed> $badges
 * @param mixed               $item
 * @param string              $context
 *
 * @return array<string,mixed>
 */
function osc_listing_row_unpaid_badge($badges, $item, $context = '')
{
    $badges = (array) $badges;
    if ($context === 'user_items' && is_array($item) && \mindstellar\listing\ListingStatus::isHeld($item)) {
        $badges['status'] = array('label' => _m('Waiting for payment'), 'class' => 'pending');
        if (!empty($item['dt_expiration'])) {
            $badges['deadline'] = array('label' => sprintf(_m('Deleted on %s if not paid'), osc_format_date((string) $item['dt_expiration'])), 'class' => 'refunded');
        }
    }

    return $badges;
}

/**
 * Gives a held listing a Publish button to the pay step, marked 'primary', and takes away its upgrade links.
 *
 * @param array<string,mixed> $actions
 * @param mixed               $item
 * @param string              $context
 *
 * @return array<string,mixed>
 */
function osc_listing_row_unpaid_actions($actions, $item, $context = '')
{
    static $quote = null;

    $actions = (array) $actions;
    if ($context !== 'user_items' || !is_array($item) || !\mindstellar\listing\ListingStatus::isHeld($item)) {
        return $actions;
    }

    $quote ??= osc_billing_next_listing_quote();
    $credits = (int) $quote['credits'];
    $publish = array(
        'label'   => $credits > 0
            ? sprintf(_mn('Publish (%d credit)', 'Publish (%d credits)', $credits), $credits)
            : _m('Publish for free'),
        'url'     => osc_billing_publish_url((int) ($item['pk_i_id'] ?? 0)),
        'class'   => 'oe-btn oe-btn--primary oe-row-primary',
        'primary' => true,
    );

    $kept = array();
    foreach ($actions as $key => $action) {
        if (!is_array($action) || ($action['group'] ?? '') !== 'promote') {
            $kept[$key] = $action;
        }
    }

    return array('publish' => $publish) + $kept;
}

/**
 * Gets status of current item.
 * b_active = true  -> item is active
 * b_active = false -> item is inactive
 *
 * @return boolean
 */
function osc_item_status()
{
    return (bool)osc_item_field('b_active');
}

/**
 * Gets secret string of current item
 *
 * @return string
 */
function osc_item_secret()
{
    return (string)osc_item_field('s_secret');
}

/**
 * Gets if current item is active
 *
 * @return boolean
 */
function osc_item_is_active()
{
    return (osc_item_field('b_active') == 1);
}

/**
 * Gets if current item is inactive
 *
 * @return boolean
 */
function osc_item_is_inactive()
{
    return (osc_item_field('b_active') == 0);
}

/**
 * Gets if current item is enabled
 *
 * @return boolean
 */
function osc_item_is_enabled()
{
    return (osc_item_field('b_enabled') == 1);
}

/**
 * Gets if item is marked as spam
 *
 * @return boolean
 */
function osc_item_is_spam()
{
    return (osc_item_field('b_spam') == 1);
}

/**
 * Gets link for mark as spam the current item
 *
 * @return string
 */
function osc_item_link_spam()
{
    return osc_core_url('item_mark', array('as' => 'spam', 'id' => osc_item_id()));
}

/**
 * Retrun link for mark as bad category the current item.
 *
 * @return string
 */
function osc_item_link_bad_category()
{
    return osc_core_url('item_mark', array('as' => 'badcat', 'id' => osc_item_id()));
}

/**
 * Gets link for mark as repeated the current item
 *
 * @return string
 */
function osc_item_link_repeated()
{
    return osc_core_url('item_mark', array('as' => 'repeated', 'id' => osc_item_id()));
}

/**
 * Gets link for mark as offensive the current item
 *
 * @return string
 */
function osc_item_link_offensive()
{
    return osc_core_url('item_mark', array('as' => 'offensive', 'id' => osc_item_id()));
}

/**
 * Gets link for mark as expired the current item
 *
 * @return string
 */
function osc_item_link_expired()
{
    return osc_core_url('item_mark', array('as' => 'expired', 'id' => osc_item_id()));
}

// DEPRECATED: This function will be removed in version 4.0
/**
 * Current page of the search pagination.
 *
 * @return int
 */
function osc_list_page()
{
    return osc_search_page();
}

// DEPRECATED: This function will be removed in version 4.0
/**
 * Total number of pages in the search pagination.
 *
 * @return int
 */
function osc_list_total_pages()
{
    return osc_search_total_pages();
}

/**
 * Gets number of items per page for current pagination
 *
 * @return int
 */
function osc_list_items_per_page()
{
    return View::getInstance()->_get('items_per_page');
}

/**
 * Gets total number of comments of current item
 *
 * @return int|string|false False when the item id is null
 */
function osc_item_total_comments()
{
    return ItemComment::getInstance()->totalComments(osc_item_id());
}

/**
 * Gets page of comments in current pagination
 *
 * @return int
 */
function osc_item_comments_page()
{
    $page = Params::getParam('comments-page');

    if ($page > 0) {
        return (int)$page - 1;
    }

    return 0;
}

///////////////////////
// HELPERS FOR ITEMS //
///////////////////////

//////////////////////////
// HELPERS FOR COMMENTS //
//////////////////////////

/**
 * Gets id of current comment
 *
 * @return int
 */
function osc_comment_id()
{
    return (int)osc_comment_field('pk_i_id');
}

/**
 * Gets publication date of current comment
 *
 * @return string
 */
function osc_comment_pub_date()
{
    return (string)osc_comment_field('dt_pub_date');
}

/**
 * Gets title of current commnet
 *
 * @return string
 */
function osc_comment_title()
{
    return (string)osc_comment_field('s_title');
}

/**
 * Gets author name of current comment
 *
 * @return string
 */
function osc_comment_author_name()
{
    return (string)osc_comment_field('s_author_name');
}

/**
 * Gets author email of current comment
 *
 * @return string
 */
function osc_comment_author_email()
{
    return (string)osc_comment_field('s_author_email');
}

/**
 * Gets body of current comment
 *
 * @return string
 */
function osc_comment_body()
{
    return (string)osc_comment_field('s_body');
}

/**
 * Gets the star rating of current comment, 1 to 5, or null when it has none
 *
 * @return int|null
 */
function osc_comment_rating(): ?int
{
    $rating = osc_comment_field('i_rating');

    return is_numeric($rating) && (int) $rating >= 1 ? (int) $rating : null;
}

/**
 * Gets user id of current comment
 *
 * @return int
 */
function osc_comment_user_id()
{
    return (int)osc_comment_field('fk_i_user_id');
}

/**
 * Gets  link to delete the current comment of current item
 *
 * @return string
 */
function osc_delete_comment_url()
{
    return osc_core_url('item_delete_comment', array('id' => osc_item_id(), 'comment' => osc_comment_id()))
        . '&' . osc_csrf_token_url();
}

//////////////////////////////
// END HELPERS FOR COMMENTS //
//////////////////////////////

///////////////////////////
// HELPERS FOR RESOURCES //
///////////////////////////

/**
 * Gets id of current resource
 *
 * @return int
 */
function osc_resource_id()
{
    return (int)osc_resource_field('pk_i_id');
}

/**
 * Gets name of current resource
 *
 * @return string
 */
function osc_resource_name()
{
    return (string)osc_resource_field('s_name');
}

/**
 * Gets content type of current resource
 *
 * @return string
 */
function osc_resource_type()
{
    return (string)osc_resource_field('s_content_type');
}

/**
 * Gets extension of current resource
 *
 * @return string
 */
function osc_resource_extension()
{
    return (string)osc_resource_field('s_extension');
}

/**
 * Gets path of current resource
 *
 * @return string
 */
function osc_resource_path()
{
    return (string)osc_apply_filter('resource_path', osc_base_url() . osc_resource_field('s_path'), osc_resource());
}

/**
 * Gets url of current resource
 *
 * @return string
 */
function osc_resource_url()
{
    return (string)osc_apply_filter(
        'resource_url',
        osc_resource_path() . osc_resource_id() . '.' . osc_resource_field('s_extension'),
        osc_resource()
    );
}

/**
 * A human title for whatever a resource belongs to, used to build a friendly
 * download name: the listing title for an item image, the page title for a page
 * image, the display name for a user avatar. Empty string when the owner has no
 * title, or the resource is ownerless.
 *
 * @param array $resource a resource row (legacy item resource, or polymorphic)
 *
 * @return string
 */
function osc_resource_owner_title($resource)
{
    if (!is_array($resource)) {
        return '';
    }

    $ownerType  = (string)($resource['s_owner_type'] ?? '');
    $prefLocale = osc_current_ui_locale();

    // Pick a non-empty s_title from a *_description table, preferring the current locale.
    $localizedTitle = static function ($type, $id) use ($prefLocale) {
        $id = (int)$id;
        if ($id <= 0) {
            return '';
        }
        try {
            $rows = \mindstellar\storage\MediaQuery::descriptions($type, $id);
        } catch (\Throwable $e) {
            return '';
        }
        $fallback = '';
        foreach ((array)$rows as $row) {
            $title = trim((string)($row['s_title'] ?? ''));
            if ($title === '') {
                continue;
            }
            if (($row['fk_c_locale_code'] ?? '') === $prefLocale) {
                return $title;
            }
            if ($fallback === '') {
                $fallback = $title;
            }
        }

        return $fallback;
    };

    if ($ownerType === '' && !empty($resource['fk_i_item_id'])) {
        return $localizedTitle('item', $resource['fk_i_item_id']);
    }
    if ($ownerType === 'user') {
        $user = User::getInstance()->findByPrimaryKey((int)($resource['i_owner_id'] ?? 0));
        if (is_array($user)) {
            $name = trim((string)($user['s_name'] ?? ''));

            return $name !== '' ? $name : trim((string)($user['s_username'] ?? ''));
        }

        return '';
    }
    if ($ownerType === 'page') {
        return $localizedTitle('page', $resource['i_owner_id'] ?? 0);
    }

    return '';
}

/**
 * A human-friendly download filename for a resource: a slug of its owner's title
 * plus the resource id and variant, e.g. "red-toyota-corolla-4831.jpg" or
 * "jane-doe-12-thumbnail.png". Falls back to the owner type, then "file", so the
 * result is always a valid, unique name — the id keeps it collision-free and the
 * extension is the stored one. The slug is hard-limited to [a-z0-9-] so the value
 * is safe to place in a Content-Disposition header.
 *
 * Filter: resource_download_filename (name, resource, variant).
 *
 * @param array  $resource
 * @param string $variant  one of ResourceLocator::variants()
 *
 * @return string
 */
function osc_resource_download_filename($resource, $variant = '')
{
    $id  = (int)($resource['pk_i_id'] ?? 0);
    $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)($resource['s_extension'] ?? '')));
    if ($ext === '') {
        $ext = 'bin';
    }

    $label = osc_resource_owner_title($resource);
    if (trim((string)$label) === '') {
        $ownerType = (string)($resource['s_owner_type'] ?? '');
        $label     = $ownerType !== '' ? $ownerType : 'file';
    }

    // Hard whitelist to [a-z0-9-]: independent of osc_sanitizeString's quirks this
    // guarantees no quotes, CR/LF or other header-unsafe bytes reach the header.
    $slug = strtolower((string)osc_sanitizeString($label));
    $slug = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9-]+/', '-', $slug)), '-');
    if ($slug === '') {
        $slug = 'file';
    }
    if (strlen($slug) > 60) {
        $slug = rtrim(substr($slug, 0, 60), '-');
    }

    $variantLabel = $variant !== '' ? '-' . ltrim($variant, '_') : '';
    $name         = $slug . '-' . $id . $variantLabel . '.' . $ext;

    return (string)osc_apply_filter('resource_download_filename', $name, $resource, $variant);
}

/**
 * Download URL for the current resource in the loop, routed through the resource
 * controller so the file is delivered with a friendly Content-Disposition name.
 * Inline display should keep using osc_resource_url() (direct static/CDN); this
 * is for an explicit "Download" link. $variant is one of ResourceLocator::variants().
 *
 * Filter: resource_download_url (url, resource, variant).
 *
 * @param string $variant
 *
 * @return string
 */
function osc_resource_download_url($variant = '')
{
    $resource = osc_resource();
    $id       = (int)osc_resource_id();
    $type     = (is_array($resource) && !empty($resource['s_owner_type']))
        ? (string)$resource['s_owner_type']
        : 'item';

    $params = array('page' => 'resource', 'action' => 'download', 'id' => $id, 'type' => $type);
    if ($variant !== '') {
        $params['variant'] = $variant;
    }

    $url = osc_base_url(true) . '?' . http_build_query($params);

    return (string)osc_apply_filter('resource_download_url', $url, $resource, $variant);
}

/**
 * Alt text for the photo the resource loop is on: the title of the listing it belongs to.
 *
 * Core had no answer here, so every theme either wrote `alt=""` on listing photos or left the
 * attribute off. Costs no query — the listing is already the current one in the loop.
 *
 * Returns '' when there is no listing in scope, which is the correct alt for a decorative
 * image and keeps a theme from printing the word "Array".
 *
 * @return string
 */
function osc_resource_alt()
{
    $title = function_exists('osc_item_title') ? trim((string)osc_item_title()) : '';

    return (string)osc_apply_filter('resource_alt', $title, osc_resource());
}

/**
 * Gets thumbnail url of current resource
 *
 * @return string
 */
function osc_resource_thumbnail_url()
{
    return (string)osc_apply_filter(
        'resource_thumbnail_url',
        osc_resource_path() . osc_resource_id() . '_thumbnail.' . osc_resource_field('s_extension'),
        osc_resource()
    );
}

/**
 * Gets preview url of current resource
 *
 * @return string
 * @since 2.3.7
 */
function osc_resource_preview_url()
{
    return (string)osc_apply_filter(
        'resource_preview_url',
        osc_resource_path() . osc_resource_id() . '_preview.' . osc_resource_field('s_extension'),
        osc_resource()
    );
}

/**
 * Gets original resource url of current resource
 *
 * @return string
 */
function osc_resource_original_url()
{
    return (string)osc_apply_filter(
        'resource_original_url',
        osc_resource_path() . osc_resource_id() . '_original.' . osc_resource_field('s_extension'),
        osc_resource()
    );
}

/**
 * Set the internal pointer of array resources to its first element, and return it.
 *
 * @return mixed The first resource, or array() when there is none
 * @since 2.3.6
 */
function osc_reset_resources()
{
    return View::getInstance()->_reset('resources');
}

///////////////////////////////
// END HELPERS FOR RESOURCES //
///////////////////////////////

/////////////
// DETAILS //
/////////////

/**
 * Gets next item if there is, else return null
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_items()
{
    if (View::getInstance()->_exists('resources')) {
        View::getInstance()->_erase('resources');
    }
    if (View::getInstance()->_exists('item_category')) {
        View::getInstance()->_erase('item_category');
    }
    if (View::getInstance()->_exists('metafields')) {
        View::getInstance()->_erase('metafields');
    }
    if (View::getInstance()->_get('itemLoop') !== 'items') {
        View::getInstance()->_exportVariableToView('oldItem', View::getInstance()->_get('item'));
        View::getInstance()->_exportVariableToView('itemLoop', 'items');
    }
    $item = View::getInstance()->_next('items');
    if (!$item) {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
        View::getInstance()->_exportVariableToView('itemLoop', '');
    } else {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_current('items'));
    }

    return $item;
}

/**
 * Set the internal pointer of array items to its first element, and return it.
 *
 * @return mixed The first item, or array() when there is none
 */
function osc_reset_items()
{
    View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
    View::getInstance()->_exportVariableToView('itemLoop', '');

    return View::getInstance()->_reset('items');
}

/**
 * Set the internal pointer of array latestItems to its first element, and return it.
 *
 * @return mixed The first item, or array() when there is none
 * @since 2.4
 */
function osc_reset_latest_items()
{
    View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
    View::getInstance()->_exportVariableToView('itemLoop', '');

    return View::getInstance()->_reset('latestItems');
}

/**
 * Gets number of items in current array items
 *
 * @return int
 */
function osc_count_items()
{
    return (int)View::getInstance()->_count('items');
}

/**
 * Gets number of resources in array resources of current item
 *
 * @return int
 */
function osc_count_item_resources()
{
    if (!View::getInstance()->_exists('resources')) {
        View::getInstance()
            ->_exportVariableToView('resources', ItemResource::getInstance()->getAllResourcesFromItem(osc_item_id()));
    }

    return (int)View::getInstance()->_count('resources');
}

/**
 * Gets next item resource if there is, else return null
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_item_resources()
{
    if (!View::getInstance()->_exists('resources')) {
        View::getInstance()
            ->_exportVariableToView('resources', ItemResource::getInstance()->getAllResourcesFromItem(osc_item_id()));
    }

    return View::getInstance()->_next('resources');
}

/**
 * Gets current resource of current array resources of current item
 *
 * @return array<int,array<string,mixed>>
 */
function osc_get_item_resources()
{
    if (!View::getInstance()->_exists('resources')) {
        View::getInstance()
            ->_exportVariableToView('resources', ItemResource::getInstance()->getAllResourcesFromItem(osc_item_id()));
    }

    return View::getInstance()->_get('resources');
}

/**
 * The first image of each listing, as a URL, in one query. Built as osc_resource_url() and
 * its variants build it, filters included, so storage plugins still route the files.
 * It does not check the listing is public: pass only ids the page may show.
 *
 * @param int[]  $itemIds
 * @param string $variant '', 'thumbnail', 'preview' or 'original'
 *
 * @return array<int,string> listing id => URL; a listing with no image is left out
 * @since 7.0.0
 */
function osc_item_cover_urls(array $itemIds, string $variant = 'thumbnail'): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
    if (!in_array($variant, array('', 'thumbnail', 'preview', 'original'), true) || $ids === array()) {
        return array();
    }
    $rows = ItemResource::getInstance()->ofItems($ids);

    $out = array();
    foreach ($rows as $row) {
        $itemId = (int) $row['fk_i_item_id'];
        if (isset($out[$itemId]) || strpos((string) $row['s_content_type'], 'image/') !== 0) {
            continue;
        }
        $out[$itemId] = osc_get_resource_url($row, $variant);
    }

    return $out;
}

/**
 * Gets number of item comments of current item
 *
 * @return int
 */
function osc_count_item_comments()
{
    if (!View::getInstance()->_exists('comments')) {
        View::getInstance()->_exportVariableToView(
            'comments',
            ItemComment::getInstance()->findByItemID(osc_item_id(), osc_item_comments_page(), osc_comments_per_page())
        );
    }

    return View::getInstance()->_count('comments');
}

/**
 * Render the comments block for the current listing: the thread and the form.
 *
 * Comments are on by default, and the field names the add_comment action reads
 * are core's, not a theme's -- so a theme that skipped this shipped an enabled
 * feature nobody could reach. A theme calls this once inside its listing page and
 * styles the .oe-comment* classes; one that wants the markup too simply writes its
 * own block instead of calling this.
 *
 * Prints nothing when comments are disabled site-wide.
 *
 * @return void
 */
function osc_show_item_comments()
{
    if (!osc_comments_enabled()) {
        return;
    }

    // The core page stylesheet is scoped .oe-page and this block renders inside a
    // theme's own page, so it carries its own defaults instead.
    static $styled = false;
    if (!$styled && osc_core_styles_enabled()) {
        $styled = true;
        require ABS_PATH . 'oc-includes/osclass/gui/item-comments-style.php';
    }

    require ABS_PATH . 'oc-includes/osclass/gui/item-comments-content.php';
}

/**
 * Gets next comment of current item comments
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_item_comments()
{
    if (!View::getInstance()->_exists('comments')) {
        View::getInstance()->_exportVariableToView(
            'comments',
            ItemComment::getInstance()->findByItemID(osc_item_id(), osc_item_comments_page(), osc_comments_per_page())
        );
    }

    return View::getInstance()->_next('comments');
}

//////////
// HOME //
//////////

/**
 * Gets next item of latest items query
 *
 * @param int|null            $total_latest_items
 * @param array<string,mixed> $options
 * @param bool                $withPicture
 *
 * @return bool True while another item is available
 */
function osc_has_latest_items($total_latest_items = null, $options = array(), $withPicture = false)
{
    // if we don't have the latest items loaded, do the query
    if (!View::getInstance()->_exists('latestItems')) {
        $search = Search::getInstance();
        if (!is_numeric($total_latest_items)) {
            $total_latest_items = osc_max_latest_items();
        }

        $items = $search->getLatestItems($total_latest_items, $options, $withPicture);
        // Batch-load item-upgrade state for the home page's listing the same way the search/category path does.
        osc_prime_item_upgrades($items);
        View::getInstance()->_exportVariableToView('latestItems', $items);
    }

    // keys we want to erase from View
    $to_erase = array('resources', 'item_category', 'metafields');
    foreach ($to_erase as $t) {
        if (View::getInstance()->_exists($t)) {
            View::getInstance()->_erase($t);
        }
    }

    // set itemLoop to latest if it's the first time we enter here
    if (View::getInstance()->_get('itemLoop') !== 'latest') {
        View::getInstance()->_exportVariableToView('oldItem', View::getInstance()->_get('item'));
        View::getInstance()->_exportVariableToView('itemLoop', 'latest');
    }

    // get next item
    $item = View::getInstance()->_next('latestItems');

    if (!$item) {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
        View::getInstance()->_exportVariableToView('itemLoop', '');
    } else {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_current('latestItems'));
    }

    // reset the loop once we finish just in case we want to use it again
    if (!$item && View::getInstance()->_count('latestItems') > 0) {
        View::getInstance()->_reset('latestItems');
    }

    return $item;
}

/**
 * Gets number of latest items
 *
 * @param int|null                 $total_latest_items
 * @param array<string,mixed>|null $options
 *
 * @return int
 */
function osc_count_latest_items($total_latest_items = null, $options = array())
{
    if (!View::getInstance()->_exists('latestItems')) {
        $search = Search::getInstance();
        if (!is_numeric($total_latest_items)) {
            $total_latest_items = osc_max_latest_items();
        }
        if (is_array($options) && empty($options)) {
            $options = osc_get_subdomain_params();
        } elseif ($options == null) {
            $options = array();
        }
        $items = $search->getLatestItems($total_latest_items, $options);
        osc_prime_item_upgrades($items);
        View::getInstance()->_exportVariableToView('latestItems', $items);
    }

    return (int)View::getInstance()->_count('latestItems');
}

//////////////
// END HOME //
//////////////

/**
 * Live listings like one listing, best first: same category and shared title words by
 * default, or what a search plugin picks. Also loads them into the custom loop, so
 * `while (osc_has_custom_items())` walks them; that replaces any list already in the loop.
 *
 * @param int|null            $itemId  the current listing when null
 * @param int                 $limit   1 to 20
 * @param array<string,mixed> $filters same_category (default true), same_country, same_region,
 *                                     with_photos, premium_only
 *
 * @return array<int,array<string,mixed>> listing rows
 * @since 7.0.0
 */
function osc_related_listings($itemId = null, $limit = 6, $filters = array())
{
    $itemId = $itemId === null ? (int)osc_item_id() : (int)$itemId;
    $source = View::getInstance()->_exists('item') ? (array) View::getInstance()->_get('item') : null;
    $rows   = \mindstellar\listing\RelatedListings::rows($itemId, (int)$limit, (array)$filters, $source);
    $rows   = $rows === array() ? array() : Item::getInstance()->extendData($rows);
    View::getInstance()->_exportVariableToView('customItems', $rows);

    return $rows;
}

/**
 * Gets next item of custom items
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_custom_items()
{
    if (View::getInstance()->_exists('resources')) {
        View::getInstance()->_erase('resources');
    }
    if (View::getInstance()->_exists('item_category')) {
        View::getInstance()->_erase('item_category');
    }
    if (View::getInstance()->_exists('metafields')) {
        View::getInstance()->_erase('metafields');
    }
    if (View::getInstance()->_get('itemLoop') != 'custom') {
        View::getInstance()->_exportVariableToView('oldItem', View::getInstance()->_get('item'));
        View::getInstance()->_exportVariableToView('itemLoop', 'custom');
    }
    $item = View::getInstance()->_next('customItems');
    if (!$item) {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
        View::getInstance()->_exportVariableToView('itemLoop', '');
    } else {
        View::getInstance()->_exportVariableToView('item', View::getInstance()->_current('customItems'));
    }

    return $item;
}

/**
 * Gets number of custom items
 *
 * @return int
 */
function osc_count_custom_items()
{
    return (int)View::getInstance()->_count('customItems');
}

/**
 * Set the internal pointer of array customItems to its first element, and return it.
 *
 * @return mixed The first item, or array() when there is none
 * @since 2.4
 */
function osc_reset_custom_items()
{
    View::getInstance()->_exportVariableToView('item', View::getInstance()->_get('oldItem'));
    View::getInstance()->_exportVariableToView('itemLoop', '');

    return View::getInstance()->_reset('customItems');
}

/**
 * Formats the price using the appropiate currency.
 *
 * @param float|int|null $price  In millionths of the currency unit
 * @param string|null    $symbol   Defaults to the current item's currency symbol
 * @param string|null    $currency Code whose decimals apply; defaults to the current item's, then the site's
 *
 * @return string
 */
function osc_format_price($price, $symbol = null, $currency = null)
{
    if ($price === null) {
        return osc_apply_filter('item_price_null', __('Check with seller'));
    }
    if ($price == 0) {
        return osc_apply_filter('item_price_zero', __('Free'));
    }

    $itemCode = osc_item_currency();
    $code     = $currency !== null && $currency !== '' ? (string) $currency : $itemCode;
    $row      = null;
    if ($symbol == null) {
        $row    = Currency::getInstance()->findByPrimaryKey($itemCode);
        $symbol = is_array($row) ? $row['s_description'] : '';
    }
    // The item's currency row already holds its decimals, so a listing price needs no second lookup.
    $decimals = $code === $itemCode && isset($row['i_decimals'])
        ? (int) $row['i_decimals']
        : \mindstellar\currency\Money::decimals($code === '' ? null : $code);

    $currencyFormat = \mindstellar\currency\Money::display((int) round((float) $price), (string) $symbol, $decimals);

    return osc_apply_filter('item_price', $currencyFormat);
}

/**
 * Gets number of items
 *
 * @return int
 * @deprecated since 2.4; use osc_count_items()
 */
function osc_priv_count_items()
{
    return (int)View::getInstance()->_count('items');
}

/**
 * Gets number of item resources
 *
 * @return int
 * @deprecated since 2.4; use osc_count_item_resources()
 */
function osc_priv_count_item_resources()
{
    return (int)View::getInstance()->_count('resources');
}

/***************
 * META FIELDS *
 ***************/

/**
 * Gets number of item meta field
 *
 * @return integer
 */
function osc_count_item_meta()
{
    if (!View::getInstance()->_exists('metafields')) {
        View::getInstance()->_exportVariableToView('metafields', \mindstellar\fields\FieldQuery::forItem((int) osc_item_id()));
    }

    return View::getInstance()->_count('metafields');
}

/**
 * Gets next item meta field if there is, else return null
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_item_meta()
{
    if (!View::getInstance()->_exists('metafields')) {
        View::getInstance()->_exportVariableToView('metafields', \mindstellar\fields\FieldQuery::forItem((int) osc_item_id()));
    }

    return View::getInstance()->_next('metafields');
}

/**
 * Gets item meta fields
 *
 * @return array<int,array<string,mixed>>
 */
function osc_get_item_meta()
{
    if (!View::getInstance()->_exists('metafields')) {
        View::getInstance()->_exportVariableToView('metafields', \mindstellar\fields\FieldQuery::forItem((int) osc_item_id()));
    }

    return View::getInstance()->_get('metafields');
}

/**
 * Gets item meta field
 *
 * @return array<string,mixed>|string Empty string when there is none
 */
function osc_item_meta()
{
    return View::getInstance()->_current('metafields');
}

/**
 * Gets item meta value
 *
 * @return string
 */
function osc_item_meta_value()
{
    $meta  = osc_item_meta();
    //check if s_meta json is in $meta
    $sMetaArray = [];
    if (isset($meta['s_meta'])) {
        $sMetaArray = json_decode($meta['s_meta'], true);
    }

    $value = osc_field($meta, 's_value', '');
    $value = osc_apply_filter('osc_item_meta_value_pre_filter', $value, $meta);
    if ($meta['e_type'] == 'DATEINTERVAL' || $meta['e_type'] == 'DATE') {
        if (is_array($value)) {
            // from [date_from] to [date_to]
            if (isset($value['from']) && $value['from'] != '' && is_numeric($value['from']) && isset($value['to'])
                && $value['to'] != ''
                && is_numeric($value['to'])
            ) {
                $return = __('From') . ' ' . \mindstellar\utility\Escape::htmlEntities(date(osc_date_format(), $value['from']), ENT_COMPAT, 'UTF-8');
                $return .= ' ' . __('to') . ' ' . \mindstellar\utility\Escape::htmlEntities(
                    date(osc_date_format(), $value['to']),
                    ENT_COMPAT,
                    'UTF-8'
                );

                return $return;
            }

            return '';
        } else {
            if ($value != '' && is_numeric($value)) {
                return \mindstellar\utility\Escape::htmlEntities(date(osc_date_format(), $value), ENT_COMPAT, 'UTF-8');
            }

            return '';
        }
    } elseif ($meta['e_type'] == 'CHECKBOX') {
        // Theme-agnostic: return translatable Yes/No text, not an <img> that assumes the
        // active theme ships images/tick.png + cross.png (only the legacy bender theme
        // does, so every other theme rendered a broken image). Themes/plugins wanting an
        // icon can override via the 'item_meta_checkbox_value' filter.
        $checked = ((string) $value === '1');
        $label   = $checked ? __('Yes') : __('No');

        return osc_apply_filter('item_meta_checkbox_value', osc_esc_html($label), $checked, $meta);
    } elseif ($meta['e_type'] == 'URL') {
        if ($value != '') {
            $attributes  = 'rel="noopener nofollow"';
            //check if b_new_tab is enabled in $meta['s_meta'] json
            if (isset($sMetaArray['b_new_tab']) && $sMetaArray['b_new_tab'] == 1) {
                $attributes .= ' target="_blank"';
            }

            // The stored value is user input: only an http(s) URL becomes a link, and both the
            // link and its text are escaped.
            $url = trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'));
            if (!preg_match('~^https?://~i', $url)) {
                // Drop any other scheme (javascript:, data:, ftp://), but keep host:port.
                $url = 'http://' . ltrim(preg_replace('~^[a-z][a-z0-9+.-]*:(?!\d)~i', '', $url), '/');
            }

            return '<a href="' . osc_esc_html($url) . '" ' . $attributes . '>' . osc_esc_html($url) . '</a>';
        } else {
            return '';
        }
    } elseif ($meta['e_type'] == 'TEXTAREA') {
        $value = nl2br(\mindstellar\utility\Escape::htmlEntities($value));
        $value = osc_apply_filter('osc_item_meta_textarea_value_filter', $value, $meta);

        return $value;
    } elseif ($meta['e_type'] == 'DROPDOWN' || $meta['e_type'] == 'RADIO') {
        return osc_esc_html(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'));
    } else {
        $value = nl2br(\mindstellar\utility\Escape::htmlEntities($value));
        $value = osc_apply_filter('osc_item_meta_value_filter', $value, $meta);

        return $value;
    }
}

/**
 * Gets item meta name
 *
 * @return string
 */
function osc_item_meta_name()
{
    return osc_field(osc_item_meta(), 's_name', '');
}

/**
 * Gets item meta id
 *
 * @return int|string
 */
function osc_item_meta_id()
{
    return osc_field(osc_item_meta(), 'pk_i_id', '');
}

/**
 * Gets item meta slug
 *
 * @return string
 */
function osc_item_meta_slug()
{
    return osc_field(osc_item_meta(), 's_slug', '');
}

/**
 * Gets total number of active items
 *
 * @return int|string
 */
function osc_total_active_items()
{
    return Item::getInstance()->totalItems(null, 'ACTIVE|ENABLED|NOTEXPIRED');
}

/**
 * Gets total number of all items
 *
 * @return int|string
 */
function osc_total_items()
{
    return Item::getInstance()->totalItems(null);
}

/**
 * Gets total number of active items today
 *
 * @return int|string
 */
function osc_total_active_items_today()
{
    return Item::getInstance()->totalItems(null, 'ACTIVE|ENABLED|NOTEXPIRED|TODAY');
}

/**
 * Gets total number of all items today
 *
 * @return int|string
 */
function osc_total_items_today()
{
    return Item::getInstance()->totalItems(null, 'TODAY');
}

/**
 * Perform a search based on custom filters and conditions
 * export the results to a variable to be able to manage it
 * from custom_items' helpers
 *
 *  Examples:
 *  Only one keyword
 *  osc_query_item("keyword=value1,value2,value3,...")
 *
 *  Multiple keywords
 *  osc_query_item(array(
 *      'keyword1' => 'value1,value2',
 *      'keyword2' => 'value3,value4'
 *  ))
 *
 * Real live examples:
 *  osc_query_item('category_name=cars,houses');
 *  osc_query_item(array(
 *      'category_name' => 'cars,houses',
 *      'city' => 'Madrid'
 *  ))
 *
 * Possible keywords:
 *  author
 *  country
 *  country_name
 *  region
 *  region_name
 *  city
 *  city_name
 *  city_area
 *  city_area_name
 *  category
 *  category_name
 *  premium
 *  results_per_page
 *  page
 *  offset
 *
 *  Any other keyword will be passed to the hook "custom_query"
 *   osc_run_hook("custom_query", $mSearch, $keyword, $value);
 *  A plugin could be created to handle those extra situation
 *
 * @param array<string,string>|string|null $params A single "keyword=value" string, or keyword => value pairs
 *
 * @return void
 * @since 3.0
 */
function osc_query_item($params = null)
{
    $mSearch = new Search();
    if ($params == null) {
        $params = array();
    } elseif (is_string($params)) {
        $keyvalue = explode('=', $params);
        $params   = array($keyvalue[0] => $keyvalue[1]);
    }
    foreach ($params as $key => $value) {
        switch ($key) {
            case 'id':
                $mSearch->addItemId((int) $value);
                break;
            case 'pattern':
                $mSearch->addPattern($value);
                break;
            case 'author':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->fromUser($t);
                }
                break;

            case 'category':
            case 'category_name':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->addCategory($t);
                }
                break;

            case 'country':
            case 'country_name':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->addCountry($t);
                }
                break;

            case 'region':
            case 'region_name':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->addRegion($t);
                }
                break;

            case 'city':
            case 'city_name':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->addCity($t);
                }
                break;

            case 'city_area':
            case 'city_area_name':
                $tmp = explode(',', $value);
                foreach ($tmp as $t) {
                    $mSearch->addCityArea($t);
                }
                break;

            case 'results_per_page':
                $mSearch->set_rpp((int) $value);
                break;

            case 'premium':
                $mSearch->onlyPremium(($value == 1 ? true : false));
                break;

            case 'page':
                $mSearch->page((int) $value);
                break;

            case 'offset':
                $mSearch->limit((int) $value);
                break;

            default:
                osc_run_hook('custom_query', $mSearch, $key, $value);
                break;
        }
    }
    View::getInstance()->_exportVariableToView('customItems', $mSearch->doSearch());
}

/**
 * Get selected map type.
 *
 * @return string
 */
function osc_item_map_type()
{
    return osc_get_preference('map_type');
}

/**
 * Id of the nearest live listing by id order: 'next' is the next higher id, 'prev' the next lower.
 * Live means what public search shows: enabled, active, not spam, and premium or not expired.
 *
 * @param string   $direction 'next' or 'prev'
 * @param int|null $itemId    Listing to start from, defaults to the current item
 *
 * @return int 0 when there is none
 * @since 6.4.0
 */
function osc_item_adjacent_id(string $direction = 'next', ?int $itemId = null): int
{
    return _osc_item_adjacent($direction, $itemId)['id'];
}

/**
 * URL of the nearest live listing by id order, as osc_item_url_from_item() builds it.
 *
 * @param string   $direction 'next' or 'prev'
 * @param int|null $itemId    Listing to start from, defaults to the current item
 *
 * @return string '' when there is none
 * @since 6.4.0
 */
function osc_item_adjacent_url(string $direction = 'next', ?int $itemId = null): string
{
    return _osc_item_adjacent($direction, $itemId)['url'];
}

/**
 * Shared lookup for the two helpers above: one query on a cache miss fetches and caches
 * both neighbours for 180 s, the empty answer too.
 *
 * @param string   $direction
 * @param int|null $itemId
 *
 * @return array{id:int,url:string}
 */
function _osc_item_adjacent(string $direction, ?int $itemId): array
{
    $itemId = $itemId ?? osc_item_id();
    if ($itemId <= 0) {
        return array('id' => 0, 'url' => '');
    }

    $dir    = $direction === 'prev' ? 'prev' : 'next';
    $locale = osc_current_ui_locale();
    $suffix = '_' . $itemId . '_' . (osc_rewrite_enabled() ? '1' : '0') . '_' . $locale;

    $found  = false;
    $cached = osc_cache_get('item_adjacent_' . $dir . $suffix, $found);
    if ($found && is_array($cached)) {
        return $cached;
    }

    // A page showing one link usually shows the other.
    $results = array();
    foreach (Item::getInstance()->findAdjacentLiveBoth($itemId, $locale) as $side => $row) {
        $results[$side] = $row === array()
            ? array('id' => 0, 'url' => '')
            : array('id' => (int)$row['pk_i_id'], 'url' => osc_item_url_from_item($row));
        osc_cache_set('item_adjacent_' . $side . $suffix, $results[$side], 180);
    }

    return $results[$dir];
}

/**
 * Declare the listing form's built-in fields once, on init (after translations load).
 * Each field's legacy callable names the old preferences its mode keeps equal.
 */
function _osc_form_slot_listing_declare(): void
{
    if (\mindstellar\form\slot\FormSlotRegistry::getInstance()->get('listing') !== null) {
        return;
    }
    $all      = array('label', 'help', 'placeholder');
    $locked   = array('modes' => array('required'), 'default' => 'required', 'words' => $all);
    $optional = array('modes' => array('optional', 'off'), 'default' => 'optional', 'words' => $all, 'width' => 'half');
    $onOff    = static fn (array $rules): string => $rules['mode'] === 'off' ? '0' : '1';
    $required = static fn (array $rules): string => $rules['mode'] === 'required' ? '1' : '0';
    $levels   = array('country' => __('Country'), 'region' => __('Country and region'), 'city' => __('Country, region and city'));

    osc_register_form_slot('listing', array(
        'title'   => __('Listing basics'),
        'applies' => __('every category'),
        'note'    => __('Every listing has these fields. They cannot be removed. Drag to change their order within a group.'),
        'groups'  => array(
            'general'  => __('General information'),
            'location' => __('Listing location'),
            'contact'  => __('Your contact information'),
        ),
        'fields'  => array(
            array('name' => 'title', 'label' => __('Title'), 'group' => 'general') + $locked,
            array('name' => 'description', 'label' => __('Description'), 'group' => 'general') + $locked,
            array(
                'name'    => 'price',
                'group'   => 'general',
                'label'   => __('Price'),
                'words'   => $all,
                'modes'   => array('required', 'optional', 'off'),
                'default' => 'optional',
                'width'   => 'half',
                'legacy'  => static fn (array $rules): array => array('enableField#f_price@items' => $onOff($rules), 'item_price_required' => $required($rules)),
            ),
            array(
                'name'    => 'photos',
                'group'   => 'general',
                'label'   => __('Photos'),
                'words'   => array('label', 'help'),
                'modes'   => array('required', 'optional', 'off'),
                'default' => 'optional',
                'min'     => 1,
                'sub'     => static fn (array $rules): string => $rules['mode'] === 'required' ? sprintf(__('at least %d'), $rules['min']) : '',
                'legacy'  => static fn (array $rules): array => array(
                    'enableField#images@items' => $onOff($rules),
                    'item_photos_min'          => $rules['mode'] === 'required' ? (string) $rules['min'] : '0',
                ),
            ),
            array(
                'name'    => 'location',
                'group'   => 'location',
                'label'   => __('Location'),
                'words'   => $all,
                'modes'   => array('required', 'optional'),
                'default' => 'optional',
                'levels'  => $levels,
                'place'   => true,
                'sub'     => static fn (array $rules): string => $rules['mode'] === 'required' ? $levels[$rules['level']] : '',
                'legacy'  => static fn (array $rules): array => array(
                    'item_required_location' => $rules['mode'] === 'required' ? $rules['level'] : 'none',
                    'item_place_style'       => $rules['place_style'],
                    'item_place_from_list'   => $rules['from_list'],
                ),
            ),
            array('name' => 'city_area', 'label' => __('City area'), 'group' => 'location') + $optional,
            array('name' => 'address', 'label' => __('Address'), 'group' => 'location') + $optional,
            array(
                'name'    => 'contact_name',
                'group'   => 'contact',
                'label'   => __('Name'),
                'words'   => $all,
                'modes'   => array('required', 'optional', 'off'),
                'default' => 'optional',
                'width'   => 'half',
                'legacy'  => static fn (array $rules): array => array('item_contact_name_required' => $required($rules)),
            ),
            array('name' => 'contact_email', 'label' => __('E-mail'), 'group' => 'contact') + $locked + array('width' => 'half'),
            array(
                'name'    => 'contact_phone',
                'group'   => 'contact',
                'label'   => __('Phone'),
                'words'   => $all,
                'modes'   => array('required', 'optional', 'off'),
                'default' => 'optional',
                'width'   => 'half',
            ),
        ),
    ));
}

/**
 * How a built-in listing field is shown on the post form: 'required', 'optional' or 'off'.
 *
 * @param string $name Field name, as for osc_item_form_label()
 */
function osc_item_form_mode(string $name): string
{
    return \mindstellar\listing\ListingValidator::mode($name);
}

/**
 * The label of a built-in listing field: the admin's word, else $default, else the declared label.
 * Plain text; the caller escapes it.
 *
 * @param string $name    Field name: title, description, price, photos, location, city_area, address, contact_name, contact_email or contact_phone
 * @param string $default The label the caller would show otherwise
 */
function osc_item_form_label(string $name, string $default = ''): string
{
    $store = new \mindstellar\form\slot\FormSlotStore();
    if ($default !== '' && $store->words('listing', $name, osc_current_ui_locale())['label'] === '') {
        return $default;
    }

    return $store->label('listing', $name, osc_current_ui_locale());
}

/**
 * The help text an admin set under a built-in listing field, or ''. Plain text; the caller escapes it.
 *
 * @param string $name Field name, as for osc_item_form_label()
 */
function osc_item_form_help(string $name): string
{
    return (new \mindstellar\form\slot\FormSlotStore())->words('listing', $name, osc_current_ui_locale())['help'];
}

/**
 * The placeholder an admin set for a built-in listing field, or ''. Plain text; the caller escapes it.
 *
 * @param string $name Field name, as for osc_item_form_label()
 */
function osc_item_form_placeholder(string $name): string
{
    return (new \mindstellar\form\slot\FormSlotStore())->words('listing', $name, osc_current_ui_locale())['placeholder'];
}

/**
 * Print one built-in listing field of the post form: its label, a Required mark when it is
 * Required, and the control with the admin's help and any error. Prints nothing when it is Off.
 *
 * @param string              $name Field name, as for osc_item_form_label()
 * @param array<string,mixed> $args class, label_class, req_class, hint_class, item (the row being edited)
 *
 * @since 7.2.0
 */
function osc_item_form_field(string $name, array $args = array()): void
{
    if (!_osc_item_form_shown($name)) {
        return;
    }
    $item  = is_array($args['item'] ?? null) ? $args['item'] : null;
    $esc   = static fn (string $key): string => osc_esc_html((string) ($args[$key] ?? ''));
    $rules = (new \mindstellar\form\slot\FormSlotStore())->rules('listing', $name);
    $own   = osc_esc_html(\mindstellar\fields\FieldTypeRegistry::wrapperClass($rules['width'], $rules['class']));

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
    $label = osc_esc_html(osc_item_form_label($name));
    $mark  = osc_item_form_mode($name) === 'required'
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
            if (count(osc_get_currencies()) > 1) {
                echo '<label class="oe-sr-only" for="currency">' . osc_esc_html(__('Currency')) . '</label>';
            }
            ItemForm::currency_select(null, $item);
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
 * Whether the post form shows a built-in listing field: declared, not Off, and not turned off in the site settings.
 */
function _osc_item_form_shown(string $name): bool
{
    return \mindstellar\form\slot\FormSlotRegistry::getInstance()->field('listing', $name) !== null && osc_item_form_mode($name) !== 'off'
        && !($name === 'price' && !osc_price_enabled_at_items()) && !($name === 'photos' && !osc_images_enabled_at_items());
}

/**
 * Print the post form: each group in a fieldset with its legend, the fields in the admin's order.
 * A group with nothing to show prints nothing; a signed-in poster is not asked for name and e-mail.
 * Custom and plugin fields print once, right after Description. With $names it prints only those
 * fields, without fieldsets, so a list without 'description' prints no custom fields.
 *
 * @param string[]            $names Fields to print; the whole form when empty
 * @param array<string,mixed> $args  As for osc_item_form_field()
 *
 * @since 7.2.0
 */
function osc_item_form_fields(array $names = array(), array $args = array()): void
{
    $shown = static fn (string $name): bool => _osc_item_form_shown($name)
        && !(osc_is_web_user_logged_in() && in_array($name, array('contact_name', 'contact_email'), true));
    $print = static function (array $fields) use ($args): void {
        foreach ($fields as $name) {
            osc_item_form_field($name, $args);
            if ($name === 'description') {
                osc_is_edit_page() ? ItemForm::plugin_edit_item() : ItemForm::plugin_post_item();
            }
        }
    };
    $store = new \mindstellar\form\slot\FormSlotStore();
    if ($names !== array()) {
        $print(array_filter($store->order('listing'), static fn (string $name): bool => in_array($name, $names, true) && $shown($name)));

        return;
    }

    $labels = \mindstellar\form\slot\FormSlotRegistry::getInstance()->get('listing')['groups'] ?? array();
    foreach ($store->orderByGroup('listing') as $group => $fields) {
        $fields = array_filter($fields, $shown);
        if ($fields === array()) {
            continue;
        }
        echo '<fieldset class="oe-item-form__group oe-item-form__group--' . osc_esc_html($group) . '">'
            . '<legend class="oe-item-form__legend">' . osc_esc_html((string) ($labels[$group] ?? '')) . '</legend>';
        $print($fields);
        echo '</fieldset>';
    }
}

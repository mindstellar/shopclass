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
 * Print the custom-field inputs for the publish form.
 *
 * @param int|null $catId Category whose fields to render; null renders none
 *
 * @return void
 */
function osc_meta_publish($catId = null)
{
    echo '<div class="row">';
    FieldForm::meta_fields_input($catId);
    echo '</div>';
}

/**
 * Print the custom-field inputs for the edit form, pre-filled from the listing.
 *
 * @param int|null $catId   Category whose fields to render; null renders none
 * @param int|null $item_id Listing the stored values are read from
 *
 * @return void
 */
function osc_meta_edit($catId = null, $item_id = null)
{
    echo '<div class="row">';
    FieldForm::meta_fields_input($catId, $item_id);
    echo '</div>';
}

osc_add_hook('item_form', 'osc_meta_publish');
osc_add_hook('item_edit', 'osc_meta_edit');

/**
 * Print the custom-field inputs for the search form.
 *
 * All CF will be searchable
 *
 * @param int|null $catId Category whose fields to render; null renders none
 *
 * @return void
 */
function osc_meta_search($catId = null)
{
    FieldForm::meta_fields_search($catId === null ? null : (array) $catId);
}

osc_add_hook('search_form', 'osc_meta_search');
osc_add_hook('search_form', 'osc_search_distance_field');

/**
 * Human-readable heading for the current search: keyword prefix, category and place.
 *
 * @return string
 */
function search_title()
{
    $region   = osc_search_region();
    $city     = osc_search_city();
    $category = osc_search_category_id();
    $result   = '';

    $b_show_all = ($region == '' && $city == '' && $category == '');
    $b_category = ($category != '');
    $b_city     = ($city != '');
    $b_region   = ($region != '');

    if ($b_show_all) {
        return __('Search results');
    }

    if (osc_get_preference('seo_title_keyword') != '') {
        $result .= osc_get_preference('seo_title_keyword') . ' ';
    }

    if ($b_category && !empty($category)) {
        $cat = Category::getInstance()->findByPrimaryKey($category[0]);
        if (isset($cat['s_name'])) {
            $result .= $cat['s_name'] . ' ';
        }
    }

    if ($b_city) {
        $result .= $city;
    } elseif ($b_region) {
        $result .= $region;
    }

    return $result;
}

/**
 * Build the <title> text for the current route, suffixed with the site name off the home page.
 *
 * @return string After the meta_title_filter filter has run
 */
function meta_title()
{
    $location = Rewrite::getInstance()->get_location();
    $section  = Rewrite::getInstance()->get_section();
    $text     = '';

    switch ($location) {
        case ('item'):
            switch ($section) {
                case 'item_add':
                    $text = __('Publish a listing');
                    break;
                case 'item_edit':
                    $text = __('Edit your listing');
                    break;
                case 'send_friend':
                    $text = __('Send to a friend') . ' - ' . osc_item_title();
                    break;
                case 'contact':
                    $text = __('Contact seller') . ' - ' . osc_item_title();
                    break;
                default:
                    $text = osc_item_title() . ' ' . osc_item_city();
                    break;
            }
            break;
        case ('page'):
            $text = osc_static_page_title();
            break;
        case ('error'):
            $text = __('Error');
            break;
        case ('search'):
            $region   = osc_search_region();
            $city     = osc_search_city();
            $pattern  = osc_search_pattern();
            $category = osc_search_category_id();
            $s_page   = '';
            $i_page   = Params::getParam('iPage');

            if ($i_page && $i_page > 1) {
                $s_page = __('Page') . ' ' . $i_page . ': ';
            }

            $b_show_all = (!$region && !$city && !$pattern && empty($category));
            $b_category = !empty($category);
            $b_pattern  = ($pattern);
            $b_city     = ($city);
            $b_region   = ($region);

            $result = '';
            if ($b_show_all) {
                $result = __('Show all listings');
            }

            if ($b_pattern) {
                $result .= $pattern . ' &raquo; ';
            }

            if ($b_category && is_array($category) && count($category) > 0) {
                $cat = Category::getInstance()->findByPrimaryKey($category[0]);
                if ($cat) {
                    $result .= $cat['s_name'] . ' ';
                }
            }

            if ($b_city) {
                $result .= $city . ' &raquo; ';
            } elseif ($b_region) {
                $result .= $region . ' &raquo; ';
            }

            $result = preg_replace('|\s?&raquo;\s$|', '', $result);

            if (!$result) {
                $result = __('Search results');
            }

            $text = '';
            if (osc_get_preference('seo_title_keyword')) {
                $text .= osc_get_preference('seo_title_keyword') . ' ';
            }
            $text .= $s_page . $result;
            break;
        case ('login'):
            switch ($section) {
                case ('recover'):
                    $text = __('Recover your password');
                    break;
                case ('forgot'):
                    $text = __('Recover my password');
                    break;
                default:
                    $text = __('Sign in');
            }
            break;
        case ('register'):
            $text = __('Create a new account');
            break;

        case ('user'):
            switch ($section) {
                case ('dashboard'):
                    $text = __('Dashboard');
                    break;
                case ('items'):
                    $text = __('Manage my listings');
                    break;
                case ('alerts'):
                    $text = __('Manage my alerts');
                    break;
                case ('profile'):
                    $text = __('Update my profile');
                    break;
                case ('pub_profile'):
                    $text = __('Public profile') . ' - ' . osc_user_name();
                    break;
                case ('change_email'):
                case ('change_username'):
                case ('change_password'):
                    // One page answers all three routes.
                    $text = __('Sign-in details');
                    break;
                case ('delete'):
                    $text = __('Delete your account');
                    break;
                case ('addresses'):
                case ('addresses_post'):
                    $text = __('Addresses');
                    break;
                case ('api_access'):
                case ('api_access_post'):
                    $text = __('API access');
                    break;
            }
            break;
        case ('messages'):
            $text = Params::getParamInt('id') > 0 ? __('Conversation') : __('Messages');
            break;
        case ('billing'):
            switch ($section) {
                case ('buy'):
                case ('checkout'):
                    $text = __('Buy credits');
                    break;
                case ('orders'):
                    $text = __('Your orders');
                    break;
                default:
                    $text = __('Credits');
            }
            break;
        case ('contact'):
            $text = __('Contact');
            break;
        case ('custom'):
            $text = Rewrite::getInstance()->get_title();
            break;
        default:
            // Empty, not the site name: the tail below adds that. Setting it here
            // produced "Site - Site" on any route without a case of its own.
            $text = '';
            break;
    }

    // Parts such as the city are often empty and leave doubled or trailing spaces behind.
    $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

    if (!osc_is_home_page()) {
        if ($text != '') {
            $text .= ' - ' . osc_page_title();
        } else {
            $text = osc_page_title();
        }
    }

    // The home page skips the block above, so a route with no case of its own --
    // home included -- still ends up titled rather than blank.
    if ($text === '') {
        $text = osc_page_title();
    }

    return osc_apply_filter('meta_title_filter', $text);
}

/**
 * Description for a listing-index page: what is being listed, where, and how
 * much of it there is, before any category blurb.
 *
 * The location leads because it is the only part that differs between the
 * thousands of category-location pages a sitemap advertises, and whatever
 * trails the budget is cut. Building it the other way round — blurb first —
 * gives every city in a category the same truncated sentence.
 *
 * @return string
 */
function osc_search_meta_description()
{
    $place = osc_search_city();
    if ($place === '') {
        $place = osc_search_region();
    }
    if ($place === '') {
        $place = osc_search_country();
    }

    // A typed query describes the page better than the category it was run in.
    $subject = osc_search_pattern();
    if ($subject === '') {
        $subject = osc_search_category_name();
    }

    if ($subject !== '' && $place !== '') {
        $text = sprintf(__('%1$s in %2$s'), $subject, $place);
    } elseif ($subject !== '') {
        $text = $subject;
    } elseif ($place !== '') {
        $text = sprintf(__('Classified ads in %s'), $place);
    } else {
        // Unfiltered listing index: nothing to say that the site description
        // does not already say.
        return osc_page_description();
    }

    $total = (int)osc_search_total_items();
    if ($total > 0) {
        $text .= ' - ' . (osc_search_total_capped()
            ? sprintf(_n('%s listing', '%s listings', $total), osc_search_total_text())
            : sprintf(_n('%d listing', '%d listings', $total), $total));
    }
    $text .= '.';

    // The category blurb fills what is left, and only when enough is left for it
    // to read as a sentence rather than a cut-off fragment.
    $room = OSC_META_DESCRIPTION_LENGTH - mb_strlen($text, 'UTF-8') - 1;
    if ($room >= 40) {
        // Ask for three fewer than there is room for: osc_highlight() appends an
        // ellipsis on top of the length it is given.
        $blurb = osc_highlight(osc_search_category_description(), $room - 3, '', '');
        if ($blurb !== '') {
            $text .= ' ' . $blurb;
        }
    }

    return $text;
}

/**
 * Build the meta description for the current route.
 *
 * @return string After the meta_description_filter filter has run
 */
function meta_description()
{
    $text = '';
    if (osc_is_home_page()) {
        $text = osc_page_description();
    } elseif (osc_is_static_page()) {
        $text = osc_highlight(osc_static_page_text(), OSC_META_DESCRIPTION_LENGTH, '', '');
    } elseif (osc_is_ad_page()) {
        // The listing's own words first: they are what makes this page unlike
        // every other listing in the same category and city.
        $text = osc_highlight(osc_item_description(), OSC_META_DESCRIPTION_LENGTH, '', '');
        if ($text === '') {
            $text = trim(osc_item_category() . ' ' . osc_item_city());
        }
    } elseif (osc_is_search_page()) {
        $text = osc_search_meta_description();
    } elseif (osc_is_public_profile()) {
        // What the seller says about themselves, else who they are and where.
        $text = osc_highlight(osc_user_info(), OSC_META_DESCRIPTION_LENGTH, '', '');
        if ($text === '') {
            $text = sprintf(__('Listings by %1$s on %2$s.'), osc_user_name(), osc_page_title());
        }
    } elseif (osc_is_contact_page()) {
        $text = sprintf(__('Send a message to %s.'), osc_page_title());
    }

    return osc_apply_filter('meta_description_filter', $text);
}

/**
 * Build the meta keywords list from the current listing or search results.
 *
 * @return string After the meta_keywords_filter filter has run
 */
function meta_keywords()
{
    $text = '';
    // search
    if (osc_is_search_page()) {
        if (osc_has_items()) {
            $keywords   = array();
            $keywords[] = osc_item_category();
            if (osc_item_city() != '') {
                $keywords[] = osc_item_city();
                $keywords[] = sprintf('%s %s', osc_item_category(), osc_item_city());
            }
            if (osc_item_region() != '') {
                $keywords[] = osc_item_region();
                $keywords[] = sprintf('%s %s', osc_item_category(), osc_item_region());
            }
            if ((osc_item_city() != '') && (osc_item_region() != '')) {
                $keywords[] = sprintf('%s %s %s', osc_item_category(), osc_item_region(), osc_item_city());
                $keywords[] = sprintf('%s %s', osc_item_region(), osc_item_city());
            }
            $text = implode(', ', $keywords);
        }
        osc_reset_items();
    }
    // listing
    if (osc_is_ad_page()) {
        $keywords   = array();
        $keywords[] = osc_item_category();
        if (osc_item_city() != '') {
            $keywords[] = osc_item_city();
            $keywords[] = sprintf('%s %s', osc_item_category(), osc_item_city());
        }
        if (osc_item_region() != '') {
            $keywords[] = osc_item_region();
            $keywords[] = sprintf('%s %s', osc_item_category(), osc_item_region());
        }
        if ((osc_item_city() != '') && (osc_item_region() != '')) {
            $keywords[] = sprintf('%s %s %s', osc_item_category(), osc_item_region(), osc_item_city());
            $keywords[] = sprintf('%s %s', osc_item_region(), osc_item_city());
        }
        $text = implode(', ', $keywords);
    }

    return osc_apply_filter('meta_keywords_filter', $text);
}

/**
 * Related region or city links for the search-page footer, one row per location group.
 * Empty when friendly URLs are off, when a city is already selected, or on a query error.
 *
 * @return array<int,array<string,mixed>> Location rows carrying a total column
 */
function osc_search_footer_links()
{
    if (!osc_rewrite_enabled()) {
        return array();
    }

    $categoryID = osc_search_category_id();
    if (!empty($categoryID) && Category::getInstance()->isRoot(current($categoryID))) {
        $cat = Category::getInstance()->findSubcategories(current($categoryID));
        if (count($cat) > 0) {
            $categoryID = array();
            foreach ($cat as $c) {
                $categoryID[] = $c['pk_i_id'];
            }
        }
    }

    if (osc_search_city() != '') {
        return array();
    }

    $regionID = '';
    if (osc_search_region() != '') {
        $aRegion = Region::getInstance()->findByName(osc_search_region());
        if (isset($aRegion['pk_i_id'])) {
            $regionID = $aRegion['pk_i_id'];
        }
    }

    // $categoryID reaches here straight from the search request, so the id list
    // is cast and bound rather than pasted into the statement.
    $ids = array();
    foreach ((array)$categoryID as $c) {
        $ids[] = (int)$c;
    }

    try {
        return \mindstellar\database\Db::stringifyRows(
            (new \mindstellar\listing\ListingQuery())->footerLocations($ids, $regionID != '' ? (int)$regionID : null)
        );
    } catch (\mindstellar\database\DbException $e) {
        return array();
    }
}

/**
 * URL for one search-footer link.
 *
 * @param array<string,mixed>|null $f Footer-link row; null reuses the row exported to the view
 *
 * @return string Empty when no row was passed and none is in the view
 */
function osc_footer_link_url($f = null)
{
    if ($f === null) {
        if (View::getInstance()->_exists('footer_link')) {
            $f = View::getInstance()->_get('footer_link');
        } else {
            return '';
        }
    } else {
        View::getInstance()->_exportVariableToView('footer_link', $f);
    }
    $params = array();
    $tmp    = osc_search_category_id();
    if (isset($tmp)) {
        $params['sCategory'] = $f['fk_i_category_id'];
    }

    if (osc_search_region() == '') {
        $params['sRegion'] = $f['fk_i_region_id'];
    } else {
        $params['sCity'] = $f['fk_i_city_id'];
    }

    return osc_search_url($params);
}

/**
 * Label for one search-footer link: keyword prefix, category and location name.
 *
 * @param array<string,mixed>|null $f Footer-link row; null reuses the row exported to the view
 *
 * @return string Empty when no row was passed and none is in the view
 */
function osc_footer_link_title($f = null)
{
    if ($f == null) {
        if (View::getInstance()->_exists('footer_link')) {
            $f = View::getInstance()->_get('footer_link');
        } else {
            return '';
        }
    } else {
        View::getInstance()->_exportVariableToView('footer_link', $f);
    }
    $text = '';

    if (osc_get_preference('seo_title_keyword') != '') {
        $text .= osc_get_preference('seo_title_keyword') . ' ';
    }

    $cat = osc_get_category('id', $f['fk_i_category_id']);
    if (@$cat['s_name'] != '') {
        $text .= $cat['s_name'] . ' ';
    }

    if (osc_search_region() == '') {
        $text .= $f['s_region'];
    } else {
        $text .= $f['s_city'];
    }

    $text = trim($text);

    return $text;
}

/**
 * Instantiate the admin toolbar object.
 *
 * @return bool
 * @since  3.0
 */
function _osc_admin_toolbar_init()
{
    $adminToolbar = AdminToolbar::getInstance();

    $adminToolbar->init();
    $adminToolbar->add_menus();

    return true;
}

// and we hook our function via
osc_add_hook('init_admin', '_osc_admin_toolbar_init');

osc_add_hook('theme_activate', array(\mindstellar\category\CategoryDepth::class, 'activated'));
if (defined('OC_ADMIN') && OC_ADMIN) {
    osc_add_hook('after_init_web_theme', array(\mindstellar\category\CategoryDepth::class, 'sync'));
}

// A listing that goes live no longer waits for the approval mail, whoever made it live.
osc_add_hook('activate_item', array(\mindstellar\moderation\ListingApproval::class, 'settle'));
osc_add_hook('enable_item', array(\mindstellar\moderation\ListingApproval::class, 'settle'));
osc_add_hook('item_spam_off', array(\mindstellar\moderation\ListingApproval::class, 'settle'));

osc_add_hook('theme_activate', array(\mindstellar\image\ImageSizes::class, 'activated'));
osc_add_hook('init_admin', array(\mindstellar\image\ImageSizes::class, 'register'));

osc_add_hook('theme_activate', array(\mindstellar\menu\MenuService::class, 'placesCleared'));
if (defined('OC_ADMIN') && OC_ADMIN) {
    osc_add_hook('after_init_web_theme', array(\mindstellar\menu\MenuService::class, 'syncPlaces'));
}

/**
 * Draws admin toolbar
 *
 * @return void
 */
function osc_draw_admin_toolbar()
{
    $adminToolbar = AdminToolbar::getInstance();

    // run hook for adding
    osc_run_hook('add_admin_toolbar_menus');
    $adminToolbar->render();
}

/**
 * Add logout link
 *
 * @return void
 */
function osc_admin_toolbar_logout()
{
    AdminToolbar::getInstance()->add_menu(array(
                                              'id'    => 'logout',
                                              'title' => __('Sign out'),
                                              'href'  => osc_admin_base_url(true) . '?action=logout',
                                              'meta'  => array('class' => 'bi bi-box-arrow-right')
                                          ));
}

/**
 * Add a toolbar counter for comments awaiting moderation, when there are any.
 *
 * @return void
 */
function osc_admin_toolbar_comments()
{
    $total = \mindstellar\admin\review\ReviewQueue::getInstance()->counts()['comment.pending'] ?? 0;
    if ($total > 0) {
        $label = __('New comments');
        $title = '<i class="bi bi-chat-left-text" aria-hidden="true"></i>'
            . '<span class="toolbar-label">' . $label . '</span>'
            . '<i class="circle circle-green">' . $total . '</i>';

        AdminToolbar::getInstance()->add_menu(
            array(
                'id'    => 'comments',
                'title' => $title,
                'href'  => osc_admin_base_url(true) . '?page=comments',
                'meta'  => array('class' => 'action-btn ', 'title' => $label)
            )
        );
    }
}

/**
 * Add a toolbar counter for reported or keyword-hidden listings, when there are any.
 *
 * @return void
 */
function osc_admin_toolbar_spam()
{
    $total = \mindstellar\admin\review\ReviewQueue::reportedListings(\mindstellar\admin\review\ReviewQueue::getInstance()->counts());
    if ($total > 0) {
        $label = __('Spam');
        $title = '<i class="bi bi-shield-exclamation" aria-hidden="true"></i>'
            . '<span class="toolbar-label">' . $label . '</span>'
            . '<i class="circle circle-red">' . $total . '</i>';

        AdminToolbar::getInstance()->add_menu(
            array(
                'id'    => 'spam',
                'title' => $title,
                'href'  => osc_admin_base_url(true) . '?page=items&action=items_reported',
                'meta'  => array('class' => 'action-btn ', 'title' => $label)
            )
        );
    }
}

/**
 * Re-scan installed plugins, themes or languages for updates and save the result.
 *
 * @param string $kind 'plugins', 'themes' or 'languages'
 *
 * @return int How many have an update available
 */
function osc_update_check_scan(string $kind): int
{
    $toUpdate   = array();
    $downloaded = array();
    // Catalog failures are absorbed internally; a hard throw still must not break the admin footer poll or the CLI.
    try {
        $pending = match ($kind) {
            'plugins' => \mindstellar\market\PackageIndex::forPlugins()->pendingUpdates(),
            'themes'  => \mindstellar\market\PackageIndex::forThemes()->pendingUpdates(),
            default   => array(),
        };
    } catch (\Throwable $e) {
        $pending = array();
    }

    if ($kind === 'plugins') {
        foreach (Plugins::listAll() as $plugin) {
            $info = osc_plugin_get_info($plugin);
            if (isset($pending[dirname($plugin)])) {
                $toUpdate[] = $info['plugin_update_uri'] ?? null;
            }
            $downloaded[] = $info['plugin_update_uri'] ?? null;
        }
    } elseif ($kind === 'themes') {
        foreach (WebThemes::getInstance()->getListThemes() as $theme) {
            $info = WebThemes::getInstance()->loadThemeInfo($theme);
            if (isset($pending[$theme])) {
                $toUpdate[] = $theme;
            }
            $downloaded[] = $info['theme_update_uri'] ?? null;
        }
    } elseif ($kind === 'languages') {
        foreach (OSCLocale::getInstance()->listAll() as $lang) {
            if (osc_check_language_update($lang['pk_c_code'], $lang['s_version'])) {
                $toUpdate[] = $lang['pk_c_code'];
            }
            $downloaded[] = $lang['pk_c_code'];
        }
    } else {
        throw new InvalidArgumentException('Unknown update check: ' . $kind);
    }

    osc_update_check_save($kind, array(
        'checked'    => time(),
        'count'      => count($toUpdate),
        'to_update'  => $toUpdate,
        'downloaded' => $downloaded,
    ));

    return count($toUpdate);
}

/**
 * Number of plugins, themes or languages with an update, from the saved check unless forced.
 * Without $force it schedules a background re-check once the saved one is a day old.
 *
 * @param string $kind  'plugins', 'themes' or 'languages'
 * @param bool   $force Re-scan now instead of returning the saved count
 *
 * @return int
 */
function osc_update_check_count(string $kind, bool $force = false): int
{
    if ($force) {
        return osc_update_check_scan($kind);
    }
    $state = osc_update_check_state($kind);
    if ((time() - (int) $state['checked']) > (24 * 3600)) {
        osc_add_hook('admin_footer', 'check_' . $kind . '_admin_footer');
    }

    return (int) $state['count'];
}

/**
 * Add a toolbar counter for plugin, theme or language updates, when any are available.
 *
 * @param string $kind  'plugins', 'themes' or 'languages'
 * @param bool   $force Re-scan for updates and rebuild the entry
 *
 * @return void
 */
function osc_admin_toolbar_update_counter(string $kind, bool $force = false): void
{
    if (osc_is_moderator()) {
        return;
    }
    $entries = array(
        'plugins'   => array('update_plugin', __('Plugin updates'), 'bi-plug', '?page=plugins#update-plugins'),
        'themes'    => array('update_theme', __('Theme updates'), 'bi-brush', '?page=appearance'),
        'languages' => array('update_language', __('Language updates'), 'bi-translate', '?page=languages'),
    );
    [$id, $label, $icon, $query] = $entries[$kind];
    $total = osc_update_check_count($kind, $force);

    if ($force) {
        AdminToolbar::getInstance()->remove_menu($id);
    }
    if ($total > 0) {
        AdminToolbar::getInstance()->add_menu(
            array(
                'id'    => $id,
                'title' => '<i class="bi ' . $icon . '" aria-hidden="true"></i>'
                    . '<span class="toolbar-label">' . $label . '</span>'
                    . '<i class="circle circle-gray">' . $total . '</i>',
                'href'  => osc_admin_base_url(true) . $query,
                'meta'  => array('class' => 'action-btn ', 'title' => $label)
            )
        );
    }
}

/**
 * Add the toolbar entry announcing a core update, when one is recorded as available.
 *
 * @param bool $force Rebuild the entry rather than leaving an already-rendered one in place
 *
 * @return void
 */
function osc_admin_toolbar_update_core($force = false)
{
    if (!osc_is_moderator()) {
        if ($force) {
            AdminToolbar::getInstance()->remove_menu('update_core');
        }
        $core = osc_update_check_state('core');
        if (!empty($core['available']) && !\mindstellar\upgrade\BuildInfo::isEdge()) {
            $package = is_array($core['package'] ?? null) ? $core['package'] : array();
            // The core can also be replaced outside the admin (a new container image, a manual
            // deploy), which leaves this announcing a version already running.
            if (!isset($package['s_new_version'])
                || version_compare($package['s_new_version'], OSCLASS_VERSION, 'le')
            ) {
                osc_update_check_save('core', array('checked' => (int) $core['checked']));

                return;
            }
            $label       = __('ShopClass ') . $package['s_new_version'] . __(' is available');
            $title       = '<i class="bi bi-arrow-up-circle" aria-hidden="true"></i>'
                . '<span class="toolbar-label">' . $label . '</span>';
            AdminToolbar::getInstance()->add_menu(
                array(
                    'id'    => 'update_core',
                    'title' => $title,
                    'href'  => osc_admin_base_url(true) . '?page=tools&action=upgrade',
                    'meta'  => array('class' => 'action-btn ', 'title' => $label)
                )
            );
        }
    }
}

/**
 * Number of plugins with an update available; see osc_update_check_count().
 *
 * @param bool $force Re-scan now instead of returning the saved count
 *
 * @return int
 */
function osc_check_plugins_update($force = false)
{
    return osc_update_check_count('plugins', (bool) $force);
}

/**
 * Re-scan every installed plugin against the catalogue; see osc_update_check_scan().
 *
 * @return int
 */
function _osc_check_plugins_update()
{
    return osc_update_check_scan('plugins');
}

/**
 * Toolbar counter for plugin updates; see osc_admin_toolbar_update_counter().
 *
 * @param bool $force Re-scan for updates and rebuild the entry
 *
 * @return void
 */
function osc_admin_toolbar_update_plugins($force = false)
{
    osc_admin_toolbar_update_counter('plugins', (bool) $force);
}

/**
 * Number of themes with an update available; see osc_update_check_count().
 *
 * @param bool $force Re-scan now instead of returning the saved count
 *
 * @return int
 */
function osc_check_themes_update($force = false)
{
    return osc_update_check_count('themes', (bool) $force);
}

/**
 * Re-scan every installed theme against the catalogue; see osc_update_check_scan().
 *
 * @return int
 */
function _osc_check_themes_update()
{
    return osc_update_check_scan('themes');
}

/**
 * Toolbar counter for theme updates; see osc_admin_toolbar_update_counter().
 *
 * @param bool $force Re-scan for updates and rebuild the entry
 *
 * @return void
 */
function osc_admin_toolbar_update_themes($force = false)
{
    osc_admin_toolbar_update_counter('themes', (bool) $force);
}

/**
 * Number of languages with an update available; see osc_update_check_count().
 *
 * @param bool $force Re-scan now instead of returning the saved count
 *
 * @return int
 */
function osc_check_languages_update($force = false)
{
    return osc_update_check_count('languages', (bool) $force);
}

/**
 * Re-check every installed language against its published version; see osc_update_check_scan().
 *
 * @return int
 */
function _osc_check_languages_update()
{
    return osc_update_check_scan('languages');
}

/**
 * Toolbar counter for language updates; see osc_admin_toolbar_update_counter().
 *
 * @param bool $force Re-scan for updates and rebuild the entry
 *
 * @return void
 */
function osc_admin_toolbar_update_languages($force = false)
{
    osc_admin_toolbar_update_counter('languages', (bool) $force);
}

/**
 * Enqueue TinyMCE on the public publish and edit pages only.
 *
 * @return void
 */
function osc_item_tinymce_header()
{
    if (!osc_is_publish_page() && !osc_is_edit_page()) {
        return;
    }
    osc_enqueue_script('tiny_mce');
}

/**
 * Load what the public location and photo fields need, from the head.
 *
 * oscAutocomplete drives the location fields on the item form and the search
 * bar's town/city field; osc-uploader is the photo field.
 *
 * The search bar lives on the home and search pages in every bundled theme, so
 * those routes load the combobox too -- a theme that renders one elsewhere
 * enqueues osc-ui-common itself, from the head.
 *
 * Styles print on the header hook, so a stylesheet enqueued while the body is
 * rendering never lands -- ItemForm::ajax_photos() enqueues its own assets, but
 * by then the head has been flushed and only the script survives.
 *
 * @return void
 */
function osc_ui_common_header()
{
    $form = osc_is_publish_page() || osc_is_edit_page();
    if (!$form && !osc_is_home_page() && !osc_is_search_page()) {
        return;
    }

    osc_enqueue_script('osc-ui-common');
    osc_enqueue_style('osc-ui-common');

    if ($form) {
        osc_enqueue_script('osc-uploader');
        osc_enqueue_style('osc-uploader');
    }
}
osc_add_hook('header', 'osc_ui_common_header');
osc_add_hook('header', 'osc_head_hook_guard', 1);

/**
 * Print the TinyMCE init script for the listing description fields, in the footer.
 *
 * @return void
 */
function osc_item_tinymce_footer()
{
    if (!osc_is_publish_page() && !osc_is_edit_page()) {
        return;
    }
    ?>
    <script>
        // Vanilla (no jQuery) TinyMCE 7 init on the listing description fields. Selector-
        // based init replaces the old mode:'none' + per-textarea mceAddEditor loop; the
        // plugin/toolbar set is the same lean, basic-formatting config as the admin editor.
        document.addEventListener('DOMContentLoaded', function () {
            tinyMCE.init(<?php echo osc_tinymce_config('basic', array(
                'selector' => 'textarea[id^="description"]',
            )); ?>);
        });
    </script>
    <?php
}

if (osc_tinymce_frontend()) {
    osc_add_hook('header', 'osc_item_tinymce_header');
    osc_add_hook('footer', 'osc_item_tinymce_footer');
}

/**
 * Run the enabled Tools > Cleanup rules once, in this request: one batch per rule.
 * Returns the total number removed. The daily task and the admin's "Run cleanup now"
 * queue background jobs instead, which keep going until nothing matches.
 *
 * @return int
 * @deprecated since 7.1.0, removed in 8.0; use Cleanup::getInstance()->purge($rule, Cleanup::days($rule), Cleanup::batchLimit())
 */
function osc_run_cleanup()
{
    $engine = Cleanup::getInstance();
    $total  = 0;
    foreach (Cleanup::RULES as $rule) {
        if (Cleanup::isEnabled($rule)) {
            $total += $engine->purge($rule, Cleanup::days($rule), Cleanup::batchLimit());
        }
    }
    osc_reset_preferences();

    return $total;
}
osc_add_hook('cron_daily', array(\mindstellar\job\CleanupJobs::class, 'queue'));
osc_add_hook('cron_daily', array(\mindstellar\upgrade\AutoSecurityUpdate::class, 'run'));
osc_add_hook('cron_daily', array(\mindstellar\listing\ListingHoldJobs::class, 'queueSweep'));
// Catches city and region centres edited in the admin or the API, which no import queues.
osc_add_hook('cron_weekly', array(\mindstellar\listing\ListingPointJobs::class, 'queue'));

// Back-in-stock and price-drop alerts are mailed by a job queued on these changes.
osc_add_hook('variant_stock_changed', array(\mindstellar\listing\ProductAlerts::class, 'stockChanged'));
osc_add_hook('variant_price_changed', array(\mindstellar\listing\ProductAlerts::class, 'priceChanged'));
// The wishlist lives in t_key_value, which has no user column: export and erase it here.
osc_add_filter('personal_data_export', array(\mindstellar\listing\WishlistService::class, 'export'));
osc_add_hook('delete_user', array(\mindstellar\listing\WishlistService::class, 'erase'));
// The saved cart lives in t_key_value too.
osc_add_filter('personal_data_export', array(\mindstellar\billing\CartStore::class, 'export'));
osc_add_hook('delete_user', array(\mindstellar\billing\CartStore::class, 'erase'));
// And the address book's saved addresses.
osc_add_filter('personal_data_export', array(\mindstellar\user\AddressBook::class, 'export'));
osc_add_hook('delete_user', array(\mindstellar\user\AddressBook::class, 'erase'));
// So are the browsers asked to wake for new messages.
osc_add_filter('personal_data_export', array(\mindstellar\push\PushSubscriptions::class, 'export'));
osc_add_hook('delete_user', array(\mindstellar\push\PushSubscriptions::class, 'erase'));
// Threads name two accounts, so they are added to the export here; the account foreign keys erase them.
function osc_messaging_personal_data($out, $userId = 0)
{
    if (!is_array($out)) {
        return $out;
    }
    $rows = \mindstellar\container\Container::root()->get(\mindstellar\messaging\ConversationStore::class)->export((int) $userId);
    $out['data']['messaging'] = array(
        'retention' => \mindstellar\privacy\PersonalData::ERASE_CASCADE,
        'why'       => 'Message threads you took part in, and the text of your own messages. The other person\'s text is theirs.',
        'rows'      => $rows,
    );
    unset($out['not_included']['t_conversation'], $out['not_included']['t_message']);

    return $out;
}
osc_add_filter('personal_data_export', 'osc_messaging_personal_data');

/**
 * End time-limited premium upgrades whose date has passed, returning how many were ended.
 *
 * Also sweeps expired entitlement and item-upgrade rows on the same hourly tick -- a
 * second job for one row each would be overkill when all three are pure housekeeping
 * with no fulfilment side effects. The return value stays premium-only; nothing reads
 * it as an entitlement or item-upgrade count.
 *
 * @return int
 */
function osc_expire_premium_items()
{
    \mindstellar\billing\EntitlementStore::purge();
    \mindstellar\billing\ItemUpgradeStore::purge();

    return \mindstellar\billing\Premium::expire();
}
osc_add_hook('cron_hourly', 'osc_expire_premium_items');
osc_add_hook('cron_hourly', array(\mindstellar\search\FacetIndex::class, 'heal'));

/**
 * Print the maintenance-mode banner while maintenance mode is on.
 *
 * @return void
 */
function osc_show_maintenance()
{
    if (!defined('__OSC_MAINTENANCE__')) {
        return;
    }
    // Lockout on: only admins reach this bar, so tell them the public site
    // is down. Lockout off: everyone sees the (escaped) visitor message.
    if (osc_maintenance_lockout_enabled()) {
        $maintenanceBarText = __('Maintenance mode is on — only signed-in admins can see the site right now.');
    } else {
        $maintenanceBarText = osc_maintenance_visitor_message();
    }
    ?>
    <div id="osc-maintenance-bar" role="status">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M14.7 6.3a4 4 0 0 1-5.4 5.2l-4.6 4.6a1.5 1.5 0 0 1-2.1-2.1l4.6-4.6a4 4 0 0 1 5.2-5.4l-2.3 2.3 1.4 1.4 2.3-2.3q.5.4.9 1Z" stroke="#7a6716" stroke-width="1.6" fill="none" stroke-linejoin="round"/>
        </svg>
        <?php echo nl2br(osc_esc_html($maintenanceBarText), false); ?>
    </div>
    <style>
        #osc-maintenance-bar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 10000;
            box-sizing: border-box;
            width: 100%;
            text-align: center;
            padding: 10px 16px;
            background-color: #fdf4d2;
            color: #7a6716;
            border-bottom: 1px solid #ecdca0;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 13px;
            font-weight: 500;
        }
        /* After the footer script prepends the bar, drop fixed so it sits in flow. */
        body > #osc-maintenance-bar {
            position: relative;
            z-index: auto;
        }
        #osc-maintenance-bar svg {
            vertical-align: -3px;
            margin-inline-end: 8px;
        }
    </style>
    <script>
        (function () {
            var bar = document.getElementById('osc-maintenance-bar');
            if (bar && document.body) {
                document.body.insertBefore(bar, document.body.firstChild);
            }
        })();
    </script>
    <?php
}

// Themes run `header` inside <head> (PACKAGE-SPEC). This bar is markup, so it
// belongs on `footer`, the required hook at the end of <body>. The script
// above then prepends it as body's first child so it sits in flow at the top.
osc_add_hook('footer', 'osc_show_maintenance');

/**
 * Print the generator meta tag.
 *
 * @return void
 */
function osc_meta_generator()
{
    echo '<meta name="generator" content="Shopclass" />';
}

osc_add_hook('header', 'osc_meta_generator');

/**
 * Emit <meta name="robots" content="noindex, follow"> when a controller has marked
 * the current response as thin/empty (e.g. a valid but empty category or location
 * browse page). Keeps the URL crawlable and 200, without indexing an empty page.
 *
 * @return void
 */
function osc_meta_noindex()
{
    if (View::getInstance()->_exists('meta_noindex') && View::getInstance()->_get('meta_noindex')) {
        echo '<meta name="robots" content="noindex, follow" />';
    }
}

osc_add_hook('header', 'osc_meta_noindex');

if (osc_force_jpeg()) {
    /**
     * Force the upload_image_extension filter to jpg.
     *
     * @param string $content Extension the filter chain has produced so far
     *
     * @return string
     */
    function osc_force_jpeg_extension($content)
    {
        return 'jpg';
    }

    /**
     * Force the upload_image_mime filter to image/jpeg.
     *
     * @param string $content MIME type the filter chain has produced so far
     *
     * @return string
     */
    function osc_force_jpeg_mime($content)
    {
        return 'image/jpeg';
    }

    osc_add_filter('upload_image_extension', 'osc_force_jpeg_extension');
    osc_add_filter('upload_image_mime', 'osc_force_jpeg_mime');
} elseif (osc_image_format() === 'webp') {
    // Whether the server can write WebP is asked at upload time, not on every request.
    osc_add_filter('upload_image_extension', static fn ($content) => osc_save_webp() ? 'webp' : $content);
    osc_add_filter('upload_image_mime', static fn ($content) => osc_save_webp() ? 'image/webp' : $content);
}

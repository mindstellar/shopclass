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

use mindstellar\admin\ListPaging;
use mindstellar\currency\CurrencyCode;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingQuery;
use mindstellar\search\SearchRunner;
use mindstellar\utility\Sanitize;

/**
 * ItemsDataTable class
 *
 * @since      3.1
 * @package    Shopclass
 * @subpackage classes
 * @author     Shopclass
 */
class ItemsDataTable extends DataTable
{
    /** @var array<string,array{heading:string,link:string}> */
    private array $dateSorts = [];

    public function getData()
    {
        $data = parent::getData();
        $links = '';
        foreach ($this->dateSorts as $key => $sort) {
            if (($data['aColumns'][$key] ?? null) === $sort['heading']) {
                $links .= $sort['link'];
            }
        }
        if ($links !== '' && $data['aRows']) {
            $data['dateSorts'] = '<div class="osc-sort-links' . AdminThemes::getInstance()->classFor('sort-links') . '">' . $links . '</div>';
        }

        return $data;
    }

    /** Keep the sort links available when the date columns fold. */
    private function dateColumns(string $date, string $expiration, bool $reported = false): void
    {
        $fold = AdminThemes::getInstance()->supports('record-rows');
        foreach (['date' => __('Date'), 'expiration' => __('Expiration date')] as $key => $label) {
            $url = $key === 'date' ? $date : $expiration;
            $heading = \mindstellar\admin\ui\Form::sortLink($url, $label, $reported ? 'order_' . $key : '');
            $this->addColumn($key, $heading);
            if ($fold) {
                $ascending = Params::getParamString('sort') === $key && Params::getParamString('direction') === 'asc';
                $direction = $ascending ? 'up' : 'down';
                $link = '<a class="osc-sort-action' . AdminThemes::getInstance()->classFor('button') . '" data-tone="quiet" data-column="' . $key . '" href="' . osc_esc_html($url) . '">'
                    . osc_esc_html($label) . '<i class="bi bi-arrow-' . $direction . '" aria-hidden="true"></i></a>';
                $this->dateSorts[$key] = ['heading' => $heading, 'link' => $link];
            }
        }
    }

    /**
     * @var Search
     */
    private $mSearch;
    private $withFilters = false;
    /** @var array{0:string,1:array<int,mixed>}|null the filtered matches before the status tab narrows them; null for every listing */
    private ?array $tabMatches = null;

    /** @var array<int,string[]> why each row of the page is not live, by listing id */
    private array $reasons = array();

    /** Whether the theme shows a listing that waits for approval as waiting, not blocked. */
    private bool $showsWaiting = false;

    /**
     * The filters a request applies, each with the link that drops it. The status tab is not
     * one of them: the tab strip already shows it.
     *
     * @param array<string,mixed> $params       the request's parameters
     * @param callable|null       $categoryName category id => its name
     *
     * @return list<array{label: string, value: string, url: string}>
     * @since 7.1.0
     */
    public static function filterChips(array $params, ?callable $categoryName = null): array
    {
        $text = static fn (string $key): string => isset($params[$key]) && is_scalar($params[$key]) ? trim((string) $params[$key]) : '';
        $flag = static fn (string $key, bool $on): string => $text($key) === ($on ? '1' : '0') ? __('ON') : __('OFF');
        $categoryName ??= static function (string $id): string {
            $row = \Category::getInstance()->findByPrimaryKey((int) $id);

            return is_array($row) ? (string) ($row['s_name'] ?? $id) : $id;
        };

        // Each filter: its label, the shown value, and every parameter that goes with it.
        $filters = array(
            array(__('Pattern'), $text('sSearch'), array('sSearch')),
            array(__('Category'), $text('catId') === '' ? '' : $categoryName($text('catId')), array('catId')),
            array(__('Country'), $text('country') !== '' ? $text('country') : $text('countryId'), array('country', 'countryId', 'region', 'regionId', 'city', 'cityId')),
            array(__('Region'), $text('region') !== '' ? $text('region') : $text('regionId'), array('region', 'regionId', 'city', 'cityId')),
            array(__('City'), $text('city') !== '' ? $text('city') : $text('cityId'), array('city', 'cityId')),
            array(__('Email'), $text('user'), array('user', 'userId')),
            array(__('Item ID'), $text('itemId'), array('itemId')),
            array(__('Premium'), $text('b_premium') === '' ? '' : $flag('b_premium', true), array('b_premium')),
            array(__('Active'), $text('b_active') === '' ? '' : $flag('b_active', true), array('b_active')),
            array(__('Block'), $text('b_enabled') === '' ? '' : $flag('b_enabled', false), array('b_enabled')),
            array(__('Spam'), $text('b_spam') === '' ? '' : $flag('b_spam', true), array('b_spam')),
            array(__('Currency'), CurrencyCode::normalize($text('currency')) ?? '', array('currency')),
            array(__('Waiting for approval'), $text('waiting') === '1' ? __('ON') : '', array('waiting')),
        );
        $keep = self::keptParams($params);

        $chips = array();
        foreach ($filters as [$label, $value, $keys]) {
            if ($value === '') {
                continue;
            }
            $chips[] = array(
                'label' => $label,
                'value' => $value,
                'url'   => osc_admin_base_url(true) . '?' . http_build_query(array_diff_key($keep, array_flip($keys))),
            );
        }

        return $chips;
    }

    /**
     * The list's link for a status chip ('' is All), keeping the search, the filters and the order.
     *
     * @param array<string,mixed> $params
     */
    public static function statusUrl(array $params, string $status): string
    {
        $keep = self::keptParams($params);
        unset($keep['status'], $keep['waiting']);

        return osc_admin_base_url(true) . '?' . http_build_query($keep + ($status !== '' ? array('status' => $status) : array()));
    }

    /**
     * The request parameters that make up the current list: the page, its length and order, and every filter.
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,string>
     */
    private static function keptParams(array $params): array
    {
        $keep = array('page' => 'items');
        foreach (array('status', 'iDisplayLength', 'sort', 'direction', 'shortcut-filter', 'sSearch', 'catId', 'country', 'countryId', 'region', 'regionId', 'city', 'cityId', 'user', 'userId', 'itemId', 'b_premium', 'b_active', 'b_enabled', 'b_spam', 'currency', 'waiting') as $key) {
            if (isset($params[$key]) && is_scalar($params[$key]) && trim((string) $params[$key]) !== '') {
                $keep[$key] = trim((string) $params[$key]);
            }
        }

        return $keep;
    }

    /**
     * Registers the row_class() filter so each listing row gets its status class.
     */
    public function __construct()
    {
        parent::__construct();
        osc_add_filter('datatable_listing_class', array(&$this, 'row_class'));
    }

    /**
     * Builds the listing table, after letting plugins amend the search through
     * manage_item_search_conditions.
     *
     * @param array<string,mixed> $params Datatable request params plus the item search filters
     *
     * @return array<string,mixed> The getData() payload
     */
    public function table($params)
    {
        $this->addTableHeader();
        $this->mSearch = new Search(true);
        $this->getDBParams($params);

        osc_run_hook('manage_item_search_conditions', $this->mSearch);
        if ($this->withFilters || Plugins::hasHook('manage_item_search_conditions')) {
            $this->tabMatches = $this->mSearch->matchesStatement();
        }
        $this->addTabCondition($params);

        // A search backend may answer first; it gets the same full rows doSearch() gives.
        $answer = SearchRunner::answer($this->mSearch, 'admin', false);
        if ($answer !== null) {
            $items               = $answer['items'];
            $this->totalFiltered = (int)($answer['total'] ?? count($items));
        } else {
            $items               = $this->mSearch->doSearch();
            $this->totalFiltered = $this->mSearch->count();
        }
        $this->processData(Item::getInstance()->extendCategoryName($items));
        $this->total = $this->mSearch->countAll();

        return $this->getData();
    }

    /**
     * Listings per status tab under the current search and filters: what each tab's link lists.
     * All 0 when a plugin's condition breaks the query, as the list is then empty too.
     *
     * @return array{all:int,live:int,waiting:int,blocked:int,unpaid:int}
     */
    public function tabCounts(): array
    {
        try {
            return (new ListingQuery())->adminTabCounts($this->tabMatches);
        } catch (\mindstellar\database\DbException $e) {
            return array('all' => 0, 'live' => 0, 'waiting' => 0, 'blocked' => 0, 'unpaid' => 0);
        }
    }

    /**
     * Narrows the search to the open status tab; the old waiting=1 link opens the Waiting tab.
     *
     * @param array<string,mixed> $params
     */
    private function addTabCondition(array $params): void
    {
        $table  = Item::getInstance()->getTableName();
        $status = $params['status'] ?? null;
        if (is_string($status) && in_array($status, ListingQuery::ADMIN_TABS, true)) {
            $this->mSearch->addConditions(ListingQuery::adminTabSql($status, $table));
            $this->withFilters = true;
        }
        if (($params['waiting'] ?? null) === '1') {
            $this->mSearch->addConditions(\mindstellar\moderation\ListingReviewQuery::waitingSql($table));
            $this->withFilters = true;
        }
    }

    /**
     * Registers the listing columns, building the sort links, and runs admin_items_table.
     *
     * @return void
     */
    private function addTableHeader()
    {

        $arg_date = '&sort=date';
        if ((Params::getParam('sort') === 'date') && Params::getParam('direction') === 'desc') {
            $arg_date .= '&direction=asc';
        }
        $arg_expiration = '&sort=expiration';
        if ((Params::getParam('sort') === 'expiration') && Params::getParam('direction') === 'desc') {
            $arg_expiration .= '&direction=asc';
        }

        Rewrite::getInstance()->init();
        ListPaging::page();
        $url_base = preg_replace(
            '|&direction=([^&]*)|',
            '',
            preg_replace('|&sort=([^&]*)|', '', osc_base_url() . Rewrite::getInstance()->get_raw_request_uri())
        );

        $this->addColumn('status-border', '');
        $this->addColumn('bulkactions', $this->bulkHeader());
        $this->addColumn('status', __('Status'));
        $this->addColumn('image', __('Image'));
        $this->addColumn('title', __('Title'));
        $this->addColumn('user', __('User'));
        $this->addColumn('category', __('Category'));
        $this->addColumn('location', __('Location'));
        $this->dateColumns($url_base . $arg_date, $url_base . $arg_expiration);

        $dummy = &$this;
        osc_run_hook('admin_items_table', $dummy);
    }

    /**
     * Translates the request params into Search conditions, paging and ordering.
     *
     * @param array<string,mixed> $_get
     *
     * @return void
     */
    private function getDBParams($_get)
    {

        $this->iPage = ListPaging::page();

        $withUserId    = false;
        $no_user_email = '';
        $sanitizer     = new Sanitize();
        // get & set values
        // An item id alone skips every filter; with a status tab it must stay inside the tab.
        $tabbed = (is_string($_get['status'] ?? null) && in_array($_get['status'], ListingQuery::ADMIN_TABS, true))
            || ($_get['waiting'] ?? null) === '1';
        foreach ($_get as $k => $v) {
            if ($k === 'sSearch' && $v != '') {
                $this->mSearch->addPattern($v);
                $this->withFilters = true;
            }

            if ($k === 'userId' && $v != '') {
                $this->mSearch->fromUser($sanitizer->int($v));
                $this->withFilters = true;
                $withUserId        = true;
            }
            if ($k === 'itemId' && $v != '') {
                if ($tabbed) {
                    $this->mSearch->addConditions(Item::getInstance()->getTableName() . '.pk_i_id = ' . (int) $sanitizer->int($v));
                } else {
                    $this->mSearch->addItemId((int) $sanitizer->int($v));
                }
                $this->withFilters = true;
            }
            if ($k === 'countryId' && $v != '') {
                $this->mSearch->addCountry($v);
                $this->withFilters = true;
            }
            if ($k === 'regionId' && $v != '') {
                $this->mSearch->addRegion($v);
                $this->withFilters = true;
            }
            if ($k === 'cityId' && $v != '') {
                $this->mSearch->addCity($v);
                $this->withFilters = true;
            }
            if ($k === 'country' && $v != '') {
                $this->mSearch->addCountry($v);
                $this->withFilters = true;
            }
            if ($k === 'region' && $v != '') {
                $this->mSearch->addRegion($v);
                $this->withFilters = true;
            }

            if ($k === 'city' && $v != '') {
                $this->mSearch->addCity($v);
                $this->withFilters = true;
            }
            if ($k === 'catId' && $v != '') {
                $this->mSearch->addCategory($v);
                $this->withFilters = true;
            }
            if ($k === 'b_premium' && $v != '') {
                $this->mSearch->addFlag('b_premium', $sanitizer->int($v) === 1);
                $this->withFilters = true;
            }
            if ($k === 'b_active' && $v != '') {
                $this->mSearch->addFlag('b_active', $sanitizer->int($v) === 1);
                $this->withFilters = true;
            }
            if ($k === 'b_enabled' && $v != '') {
                $this->mSearch->addFlag('b_enabled', $sanitizer->int($v) === 1);
                $this->withFilters = true;
            }
            if ($k === 'b_spam' && $v != '') {
                $this->mSearch->addFlag('b_spam', $sanitizer->int($v) === 1);
                $this->withFilters = true;
            }
            if ($k === 'currency' && is_string($v) && ($code = CurrencyCode::normalize($v)) !== null) {
                $this->mSearch->addConditions(Item::getInstance()->getTableName() . ".fk_c_currency_code = '" . $code . "'");
                $this->withFilters = true;
            }
            if ($k === 'user' && $v != '') {
                $no_user_email = $v;
            }
        }

        // add no registered user email if userId == '' and $no_user_email != ''
        if ($no_user_email != '' && !$withUserId) {
            $this->mSearch->addContactEmail($no_user_email);
            $this->withFilters = true;
        }

        // set start and limit using iPage param
        $this->limit = ListPaging::length();
        $this->start = ListPaging::start($this->iPage, $this->limit);
        $this->mSearch->limit($this->start, $this->limit);

        $direction      = isset($_get['direction']) && !is_array($_get['direction'])
            ? (string)$_get['direction']
            : '';
        $arrayDirection = array('desc', 'asc');
        if (!in_array($direction, $arrayDirection)) {
            Params::setParam('direction', 'desc');
            $direction = 'desc';
        }

        // column sort
        $sort             = isset($_get['sort']) && !is_array($_get['sort']) ? (string)$_get['sort'] : '';
        $arraySortColumns = array('date' => 'dt_pub_date', 'expiration' => 'dt_expiration');
        if (!array_key_exists($sort, $arraySortColumns)) {
            $sort = 'dt_pub_date';
        } else {
            $sort = $arraySortColumns[$sort];
        }
        // only some fields can be ordered
        $this->mSearch->order($sort, $direction);
    }

    /**
     * Formats each listing into table cells and keeps the raw row.
     *
     * @param array<int,array<string,mixed>> $items
     *
     * @return void
     */
    private function processData($items)
    {
        if (!empty($items)) {
            $theme = AdminThemes::getInstance();
            $fullTitles = $theme->supports('full-titles');
            $records = $fullTitles && $theme->supports('record-rows');
            $this->showsWaiting = $theme->supports('listing-tabs');
            $this->reasons      = ListingOffReasons::among($items);
            $csrf_token_url = osc_csrf_token_url();
            $canOpenUsers   = !osc_is_moderator() || in_array('users', \mindstellar\admin\ModeratorAccess::pages(), true);
            foreach ($items as $aRow) {
                View::getInstance()->_exportVariableToView('item', $aRow);
                $row     = array();
                $options = array();
                // -- prepare data --
                // prepare item title
                $title = $fullTitles ? $aRow['s_title'] : mb_substr($aRow['s_title'], 0, 30, 'UTF-8');
                if ($title != $aRow['s_title']) {
                    $title .= '...';
                }
                // Escape the user-controlled title before the trusted icon markup is
                // appended, so the span below is not escaped along with it.
                $title = osc_esc_html($title);

                // Decorative "opens in a new tab" cue; hidden from assistive tech.
                $title .= '<span class="icon-new-window" aria-hidden="true"></span>';

                // Options of each row
                $options_more = array();
                $rowLink      = static fn (string $query, string $label): string => '<a href="' . osc_admin_base_url(true)
                    . '?page=items&amp;action=' . $query . '">' . $label . '</a>';
                $status       = static fn (string $value, string $label): string => $rowLink(
                    'status&amp;id=' . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;value=' . $value,
                    $label
                );
                $state = $this->get_row_status();
                $why   = $this->reasons[(int) $aRow['pk_i_id']] ?? array();
                if ($state['class'] === 'status-unpaid') {
                    $options_more[] = $rowLink('publish_free&amp;id=' . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url, __('Publish without payment'));
                    $options_more[] = $status('DISABLE', __('Block'));
                } else {
                    // Not for a listing blocked while it waited for payment.
                    if (!in_array(ListingOffReasons::UNPAID, $why, true)) {
                        $options_more[] = $aRow['b_active'] ? $status('INACTIVE', __('Deactivate')) : $status('ACTIVE', __('Activate'));
                    }
                    $options_more[] = $aRow['b_enabled'] || ListingOffReasons::onlyParents($why)
                        ? $status('DISABLE', __('Block'))
                        : $status('ENABLE', $state['class'] === 'status-waiting' ? __('Approve') : __('Unblock'));
                    // A plugin refused it: an admin may also make that a block.
                    if (in_array(ListingOffReasons::REFUSED, $why, true)) {
                        $options_more[] = $status('DISABLE', __('Block'));
                    }
                }
                if ($aRow['b_premium']) {
                    $options_more[] =
                        '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=status_premium&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;value=0">' . __('Unmark as premium')
                        . '</a>';
                } else {
                    $options_more[] =
                        '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=status_premium&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;value=1">' . __('Mark as premium')
                        . '</a>';
                }
                if ($aRow['b_spam']) {
                    $options_more[] =
                        '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=status_spam&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;value=0">' . __('Unmark as spam')
                        . '</a>';
                } else {
                    $options_more[] =
                        '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=status_spam&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;value=1">' . __('Mark as spam') . '</a>';
                }

                // general options
                $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=item_edit&amp;id='
                    . $aRow['pk_i_id'] . '">' . __('Edit') . '</a>';
                $options[] =
                    '<a onclick="return delete_dialog(\'' . $aRow['pk_i_id'] . '\');" href="' . osc_admin_base_url(true)
                    . '?page=items&amp;action=delete&amp;id[]=' . $aRow['pk_i_id'] . '">' . __('Delete') . '</a>';

                // only show if there are data
                if (ItemComment::getInstance()->totalComments($aRow['pk_i_id']) > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=comments&amp;action=list&amp;id='
                        . $aRow['pk_i_id'] . '">' . __('View comments') . '</a>';
                }
                if (ItemResource::getInstance()->countResources($aRow['pk_i_id']) > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=media&amp;action=list&amp;resourceId='
                        . $aRow['pk_i_id'] . '">' . __('View media') . '</a>';
                }

                if ((int) $aRow['fk_i_user_id'] > 0 && $canOpenUsers) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=users&amp;action=user_login&amp;id='
                        . (int) $aRow['fk_i_user_id'] . '&amp;' . $csrf_token_url . '" target="_blank">'
                        . __('Sign in as user') . '</a>';
                }

                $options_more = osc_apply_filter('more_actions_manage_items', $options_more, $aRow);
                // more actions
                $moreOptions =
                    '<li class="show-more">' . PHP_EOL
                    . '<a href="#" class="show-more-trigger" aria-label="' . osc_esc_html(__('More actions'))
                    . '" title="' . osc_esc_html(__('More actions')) . '">'
                    . '<span class="show-more-icon" aria-hidden="true"></span></a>' . PHP_EOL . '<ul>' . PHP_EOL;
                foreach ($options_more as $actual) {
                    $moreOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                $moreOptions .= '</ul>' . PHP_EOL . '</li>' . PHP_EOL;

                $options = osc_apply_filter('actions_manage_items', $options, $aRow);
                // create list of actions
                $auxOptions = '<ul>' . PHP_EOL;
                foreach ($options as $actual) {
                    $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                if (!empty($options_more)) {
                    $auxOptions .= $moreOptions;
                }
                $auxOptions .= '</ul>' . PHP_EOL;

                $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

                // fill a row
                $row['status-border'] = '';
                $row['bulkactions']   =
                    $this->bulkCheckbox($aRow['pk_i_id'], $aRow['s_title'], 'id[]', array('active' => $aRow['b_active'], 'blocked' => $aRow['b_enabled']));
                $row['status']        = $state['text'];

                // A spam-quarantined listing has no user reports behind it (that is the
                // reported-listings screen's job) — this is its only "why" surface, so
                // the lookup only runs for the rows that actually need it.
                $moderationBadge = '';
                if ($aRow['b_spam']) {
                    $modLog = ItemModerationLog::getInstance()->latestForItem((int) $aRow['pk_i_id']);
                    if ($modLog !== null) {
                        $moderationBadge = ' ' . \mindstellar\admin\ui\Form::statusBadge(
                            'spam',
                            osc_esc_html($this->moderationReasonLabel($modLog)),
                            osc_format_date($modLog['dt_date'], osc_date_format() . ' ' . osc_time_format())
                        );
                    }
                }
                $url        = osc_item_url();
                $itemUrl    = osc_esc_html($url);

                // Dedicated image column: the listing's first photo (storage-aware) or a
                // placeholder icon, linking through to the listing.
                $thumbUrl     = $this->listingThumb((int) $aRow['pk_i_id']);
                $thumbInner   = $thumbUrl !== ''
                    ? '<img src="' . osc_esc_html($thumbUrl) . '" loading="lazy" alt=""/>'
                    : '<i class="bi bi-image" aria-hidden="true"></i>';
                $row['image'] = '<a class="listing-thumb' . ($thumbUrl === '' ? ' listing-thumb--empty' : '')
                    . '" href="' . $itemUrl . '" target="_blank" rel="noopener" aria-label="'
                    . osc_esc_html(osc_item_title()) . '">' . $thumbInner . '</a>';

                // Title cell: the title link + row actions, with the moderation/spam
                // keyword badge dropped to its own line below everything.
                $row['title'] = '<a href="' . $itemUrl . '" target="_blank">' . $title . '</a>'
                    . $actions
                    . ($moderationBadge !== '' ? '<div class="listing-keyword">' . $moderationBadge . '</div>' : '');

                if ($aRow['fk_i_user_id'] != null) {
                    $row['user'] =
                        '<a href="' . osc_admin_base_url(true) . '?page=users&action=edit&id=' . $aRow['fk_i_user_id']
                        . '" target="_blank">' . osc_esc_html($aRow['s_user_name']) . '</a>';
                } else {
                    $row['user'] = osc_esc_html($aRow['s_user_name']);
                }
                $row['category']   = osc_esc_html($aRow['s_category_name']);
                $row['location']   = $this->get_row_location();
                $row['date']       = osc_admin_date($aRow['dt_pub_date']);
                $row['expiration'] =
                    ($aRow['dt_expiration'] !== '9999-12-31 23:59:59')
                        ? osc_admin_date($aRow['dt_expiration'])
                        : __('Never expires');

                $stockTitle = $row['title'];
                $row = osc_apply_filter('items_processing_row', $row, $aRow);
                if ($records && ($row['title'] ?? null) === $stockTitle) {
                    $this->addRecord('title', [
                        'url' => $url, 'target' => '_blank', 'title' => $title,
                        'after' => $actions . ($moderationBadge !== '' ? '<div class="listing-keyword">' . $moderationBadge . '</div>' : ''),
                    ]);
                }

                $this->addRow($row);
                $this->rawRows[] = $aRow;
            }
        }
    }

    /**
     * Storage-aware thumbnail URL for a listing's first image, or '' if it has none.
     *
     * @param int $itemId
     *
     * @return string
     */
    private function listingThumb($itemId)
    {
        $r = \mindstellar\listing\PhotoStore::firstImage((int) $itemId);
        if ($r === null) {
            return '';
        }

        return (string) osc_get_resource_url(array(
            'pk_i_id'        => $r['pk_i_id'],
            's_path'         => $r['s_path'],
            's_extension'    => $r['s_extension'],
            's_storage'      => $r['s_storage'] ?? 'local',
            's_content_type' => $r['s_content_type'] ?? '',
            's_owner_type'   => 'item',
            'i_owner_id'     => $itemId,
        ), 'thumbnail');
    }

    /**
     * Get the status of the row: unpaid, spam, waiting, blocked, inactive, premium, expired or active.
     *
     * @return array{class:string,text:string}
     * @since 3.2 -> 3.4.x
     *
     */
    private function get_row_status()
    {
        if (osc_item_is_unpaid()) {
            return array(
                'class' => 'status-unpaid',
                'text'  => __('Waiting for payment')
            );
        }

        if (osc_item_is_spam()) {
            return array(
                'class' => 'status-spam',
                'text'  => __('Spam')
            );
        }

        if (!osc_item_is_enabled()) {
            $why = $this->reasons[(int) osc_item_id()] ?? array();
            if ($this->showsWaiting && in_array(ListingOffReasons::APPROVAL, $why, true) && !ListingOffReasons::hasBlock($why)) {
                return array(
                    'class' => 'status-waiting',
                    'text'  => __('Waiting for approval')
                );
            }

            return array(
                'class' => 'status-blocked',
                'text'  => ListingOffReasons::label(ListingOffReasons::shown($why))
            );
        }

        if (!osc_item_is_active()) {
            return array(
                'class' => 'status-inactive',
                'text'  => __('Inactive')
            );
        }

        if (osc_item_is_premium()) {
            return array(
                'class' => 'status-premium',
                'text'  => __('Premium')
            );
        }

        if (osc_item_is_expired()) {
            return array(
                'class' => 'status-expired',
                'text'  => __('Expired')
            );
        }

        return array(
            'class' => 'status-active',
            'text'  => __('Active')
        );
    }

    /**
     * Get the location separated by commas of a row
     *
     * @return string Location separated by commas, escaped
     * @since 3.2
     *
     */
    private function get_row_location()
    {
        $location = array();
        if (osc_item_city() !== '') {
            $location[] = osc_item_city();
        }
        if (osc_item_region() !== '') {
            $location[] = osc_item_region();
        }
        if (osc_item_country() !== '') {
            $location[] = osc_item_country();
        }

        return osc_esc_html(implode(', ', $location));
    }

    /**
     * Builds the reported-listings table, joining t_item_stats and narrowing to the
     * report type the current sort column names.
     *
     * @param array<string,mixed> $params Datatable request params plus the item search filters
     *
     * @return array<string,mixed> The getData() payload
     */
    public function tableReported($params)
    {
        $this->addTableHeaderReported();
        $this->mSearch = new Search(true);
        $this->getDBParams($params);
        // only some fields can be ordered
        $direction      = Params::getParamString('direction');
        $arrayDirection = array('desc', 'asc');
        if (!in_array($direction, $arrayDirection)) {
            Params::setParam('direction', 'desc');
            $direction = 'desc';
        }

        $sort             = Params::getParamString('sort');
        $arraySortColumns = array(
            'spam'       => 'i_num_spam',
            'bad'        => 'i_num_bad_classified',
            'rep'        => 'i_num_repeated',
            'off'        => 'i_num_offensive',
            'exp'        => 'i_num_expired',
            'date'       => 'dt_pub_date',
            'expiration' => 'dt_expiration'
        );
        // Reported at all, for any reason, or hidden by the keyword filter.
        $anyReport = \mindstellar\moderation\ListingReviewQuery::ANY_REPORT
            . ' OR ' . \mindstellar\moderation\ListingReviewQuery::flaggedSql(Item::getInstance()->getTableName());

        // column sort. Sorting by one report type also narrows to it.
        if (!array_key_exists($sort, $arraySortColumns)) {
            $sort   = 'dt_pub_date';
            $filter = $anyReport;
        } else {
            $sort   = $arraySortColumns[$sort];
            $filter = in_array($sort, array('dt_pub_date', 'dt_expiration'), true)
                ? $anyReport
                : 's.' . $sort . ' > 0';
        }

        $this->mSearch->order($sort, $direction);

        // One stats row per listing, so the counters are plain columns: no aggregate to
        // build them, no GROUP BY, and therefore no HAVING -- the filter is an ordinary
        // WHERE over indexed columns.
        $this->mSearch->addTable(\ItemStats::getInstance()->getTableName() . ' s');
        $this->mSearch->addField('s.`i_num_spam` as i_num_spam');
        $this->mSearch->addField('s.`i_num_bad_classified` as i_num_bad_classified');
        $this->mSearch->addField('s.`i_num_repeated` as i_num_repeated');
        $this->mSearch->addField('s.`i_num_offensive` as i_num_offensive');
        $this->mSearch->addField('s.`i_num_expired` as i_num_expired');

        $this->mSearch->addConditions(\Item::getInstance()->getTableName() . '.pk_i_id = s.fk_i_item_id');
        $this->mSearch->addConditions('(' . $filter . ')');
        // do Search
        $this->processDataReported(Item::getInstance()->extendCategoryName($this->mSearch->doSearch()));
        $this->totalFiltered = $this->mSearch->count();
        $this->total         = $this->mSearch->count();

        return $this->getData();
    }

    /**
     * Registers the reported-listing columns, building the sort links, and runs
     * admin_items_reported_table.
     *
     * @return void
     */
    private function addTableHeaderReported()
    {

        Rewrite::getInstance()->init();
        ListPaging::page();
        $url_base       = preg_replace(
            '|&direction=([^&]*)|',
            '',
            preg_replace('|&sort=([^&]*)|', '', osc_base_url() . Rewrite::getInstance()->get_raw_request_uri())
        );
        $arg_spam       = '&sort=spam';
        $arg_bad        = '&sort=bad';
        $arg_rep        = '&sort=rep';
        $arg_off        = '&sort=off';
        $arg_exp        = '&sort=exp';
        $arg_date       = '&sort=date';
        $arg_expiration = '&sort=expiration';
        $sort           = Params::getParam('sort');
        $direction      = Params::getParam('direction');

        switch ($sort) {
            case ('spam'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_spam .= '&direction=asc';
                }
                break;
            case ('bad'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_bad .= '&direction=asc';
                }
                break;
            case ('rep'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_rep .= '&direction=asc';
                }
                break;
            case ('off'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_off .= '&direction=asc';
                }
                break;
            case ('exp'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_exp .= '&direction=asc';
                }
                break;
            case ('date'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_date .= '&direction=asc';
                }
                break;
            case ('expiration'):
                if ($direction === 'desc' || $direction == '') {
                    $arg_expiration .= '&direction=asc';
                }
                break;
            default:
                break;
        }

        $url_spam       = $url_base . $arg_spam;
        $url_bad        = $url_base . $arg_bad;
        $url_rep        = $url_base . $arg_rep;
        $url_off        = $url_base . $arg_off;
        $url_exp        = $url_base . $arg_exp;
        $url_date       = $url_base . $arg_date;
        $url_expiration = $url_base . $arg_expiration;

        $this->addColumn('bulkactions', $this->bulkHeader());
        $this->addColumn('title', __('Title'));
        $this->addColumn('user', __('User'));
        // Distinct, deduplicated reporters (one vote per person) and the recorded
        // "why hidden" reason — both new in the item-moderation log, both plainly
        // distinct from the raw, un-deduplicated i_num_* columns to their right.
        $this->addColumn('reporters', __('Unique reporters'));
        $this->addColumn('reason', __('Why hidden'));
        $this->addColumn('spam', \mindstellar\admin\ui\Form::sortLink($url_spam, __('Spam'), 'order_spam'));
        $this->addColumn(
            'bad',
            \mindstellar\admin\ui\Form::sortLink($url_bad, __('Misclassified'), 'order_bad')
        );
        $this->addColumn('rep', \mindstellar\admin\ui\Form::sortLink($url_rep, __('Duplicated'), 'order_rep'));
        $this->addColumn('exp', \mindstellar\admin\ui\Form::sortLink($url_exp, __('Expired'), 'order_exp'));
        $this->addColumn('off', \mindstellar\admin\ui\Form::sortLink($url_off, __('Offensive'), 'order_off'));
        $this->dateColumns($url_date, $url_expiration, true);

        $dummy = &$this;
        osc_run_hook('admin_items_reported_table', $dummy);
    }

    /**
     * Formats each reported listing into table cells and keeps the raw row.
     *
     * @param array<int,array<string,mixed>> $items
     *
     * @return void
     */
    private function processDataReported($items)
    {
        if (!empty($items)) {
            $csrf_token_url = osc_csrf_token_url();
            foreach ($items as $aRow) {
                View::getInstance()->_exportVariableToView('item', $aRow);
                $row     = array();
                $options = array();
                // -- prepare data --
                // prepare item title
                $title = AdminThemes::getInstance()->supports('full-titles') ? $aRow['s_title'] : mb_substr($aRow['s_title'], 0, 30, 'UTF-8');
                if ($title != $aRow['s_title']) {
                    $title .= '...';
                }

                $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_reports&amp;id='
                    . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '">' . __('Clear reports') . '</a>';
                $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                    . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=all">' . __('Clear All') . '</a>';
                if ($aRow['i_num_spam'] > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=spam">' . __('Clear Spam') . '</a>';
                }
                if ($aRow['i_num_bad_classified'] > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=bad">' . __('Clear Misclassified')
                        . '</a>';
                }
                if ($aRow['i_num_repeated'] > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=duplicated">'
                        . __('Clear Duplicated') . '</a>';
                }
                if ($aRow['i_num_offensive'] > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=offensive">' . __('Clear Offensive')
                        . '</a>';
                }
                if ($aRow['i_num_expired'] > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=clear_stat&amp;id='
                        . $aRow['pk_i_id'] . '&amp;' . $csrf_token_url . '&amp;stat=expired">' . __('Clear Expired')
                        . '</a>';
                }
                if (count($options) > 0) {
                    $options[] = '<a href="' . osc_admin_base_url(true) . '?page=items&amp;action=item_edit&amp;id='
                        . $aRow['pk_i_id'] . '">' . __('Edit') . '</a>';
                    $options[] = '<a onclick="return delete_dialog(\'' . $aRow['pk_i_id'] . '\');" href="'
                        . osc_admin_base_url(true) . '?page=items&amp;action=delete&amp;id[]=' . $aRow['pk_i_id']
                        . '&amp;' . $csrf_token_url . '">' . __('Delete') . '</a>';
                }

                // create list of actions
                $auxOptions = '<ul>' . PHP_EOL;
                foreach ($options as $actual) {
                    $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                $auxOptions .= '</ul>' . PHP_EOL;

                $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

                // fill a row
                $row['bulkactions'] =
                    $this->bulkCheckbox($aRow['pk_i_id'], $aRow['s_title'], 'id[]', array('active' => $aRow['b_active'], 'blocked' => $aRow['b_enabled']));
                $url = osc_item_url();
                $row['title']       = '<a href="' . osc_esc_html($url) . '" target="_blank">' . osc_esc_html($title) . '</a>' . $actions;
                $row['user']        = osc_esc_html($aRow['s_user_name']);
                $row['reporters']   = $this->reportersCell((int) $aRow['pk_i_id']);
                $row['reason']      = $this->reasonCell((int) $aRow['pk_i_id']);
                $row['spam']        = $aRow['i_num_spam'];
                $row['bad']         = $aRow['i_num_bad_classified'];
                $row['rep']         = $aRow['i_num_repeated'];
                $row['exp']         = $aRow['i_num_expired'];
                $row['off']         = $aRow['i_num_offensive'];
                $row['date']        = osc_admin_date($aRow['dt_pub_date']);
                $row['expiration']  =
                    ($aRow['dt_expiration'] !== '9999-12-31 23:59:59')
                        ? osc_admin_date($aRow['dt_expiration'])
                        : __('Never expires');

                $stockTitle = $row['title'];
                $row = osc_apply_filter('items_processing_reported_row', $row, $aRow);
                if (AdminThemes::getInstance()->supports('full-titles') && AdminThemes::getInstance()->supports('record-rows')
                    && ($row['title'] ?? null) === $stockTitle) {
                    $this->addRecord('title', [
                        'url' => $url, 'target' => '_blank', 'title' => osc_esc_html($title), 'after' => $actions,
                    ]);
                }

                $this->addRow($row);
                $this->rawRows[] = $aRow;
            }
        }
    }

    /**
     * The "Unique reporters" cell: the deduplicated, one-vote-per-person count
     * from t_item_report_log, with the per-reason breakdown on hover. Deliberately
     * distinct from the raw i_num_* columns, which count every report including
     * repeats from the same person.
     *
     * @param int $itemId
     *
     * @return string
     */
    private function reportersCell($itemId)
    {
        $count = ItemReport::getInstance()->countReporters($itemId);
        if ($count === 0) {
            return '<span class="text-muted">' . osc_esc_html(__('None')) . '</span>';
        }

        $parts = array();
        foreach (ItemReport::getInstance()->reasonBreakdown($itemId) as $reason => $reasonCount) {
            $parts[] = osc_esc_html($reason) . ': ' . (int) $reasonCount;
        }

        return trim(osc_admin_count((int) $count, '', implode(', ', $parts)));
    }

    /**
     * The "Why hidden" cell: the latest t_item_moderation_log entry for this
     * item, if any — the durable record of what quarantined or auto-blocked it.
     *
     * @param int $itemId
     *
     * @return string
     */
    private function reasonCell($itemId)
    {
        $modLog = ItemModerationLog::getInstance()->latestForItem($itemId);
        $since  = $modLog === null ? null : (int) strtotime((string) $modLog['dt_date']);
        if (\mindstellar\moderation\ListingApproval::editWaitsSince((int) $itemId, $since)) {
            return \mindstellar\admin\ui\Form::statusBadge('spam', osc_esc_html(__('Edited, waits for approval')));
        }
        if ($modLog === null) {
            return '';
        }

        return \mindstellar\admin\ui\Form::statusBadge(
            'spam',
            osc_esc_html($this->moderationReasonLabel($modLog)),
            osc_format_date($modLog['dt_date'], osc_date_format() . ' ' . osc_time_format())
        );
    }

    /**
     * Render a short "why hidden" label from a moderation-log row —
     * `keyword: "viagra"` for a keyword hit, `reports: 5` for a report-threshold
     * auto-block. The caller is responsible for escaping; this returns raw text.
     *
     * @param array<string,mixed> $modLog a t_item_moderation_log row
     *
     * @return string
     */
    private function moderationReasonLabel($modLog)
    {
        if ($modLog['s_source'] === 'keyword') {
            return sprintf('%s: "%s"', __('keyword'), $modLog['s_reason']);
        }
        if ($modLog['s_source'] === 'report_threshold') {
            // Stored as "reports:5" (osc_item_report_record()) — add the space back.
            return str_replace(':', ': ', (string) $modLog['s_reason']);
        }

        return (string) $modLog['s_reason'];
    }

    /**
     * Whether any search filter was applied, after the manage_item_search_with_filters filter.
     *
     * @return bool
     */
    public function withFilters()
    {
        return osc_apply_filter('manage_item_search_with_filters', $this->withFilters);
    }

    /**
     * datatable_listing_class filter: appends the status class for a listing row.
     *
     * @param string[]            $class
     * @param array<string,mixed> $rawRow The raw item row
     * @param array<string,mixed> $row    The formatted row
     *
     * @return string[]
     */
    public function row_class($class, $rawRow, $row)
    {
        View::getInstance()->_exportVariableToView('item', $rawRow);
        $status  = $this->get_row_status();
        $class[] = $status['class'];
        View::getInstance()->_erase('item');

        return $class;
    }
}

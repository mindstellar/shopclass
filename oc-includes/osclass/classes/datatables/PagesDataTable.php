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
 * PagesDataTable class
 *
 * @since      3.1
 * @package    Shopclass
 * @subpackage classes
 * @author     Shopclass
 */
use mindstellar\admin\ListPaging;
use mindstellar\widgets\PageBlocks;

class PagesDataTable extends DataTable
{
    private $total_filtered;

    /**
     * Builds the static-pages listing for the admin datatable.
     *
     * @param array<string,mixed> $params Datatable request params (iPage, iDisplayLength)
     *
     * @return array<string,mixed> The getData() payload
     */
    public function table($params)
    {

        $this->addTableHeader();

        $this->limit = ListPaging::length();
        $this->start = ListPaging::start(ListPaging::page(), $this->limit);

        $this->total = Page::getInstance()->count(0);
        $pages       = Page::getInstance()->listAll(0, null, null, $this->start, $this->limit);
        $this->processData($pages);

        $this->total_filtered = $this->total;
        $this->totalFiltered  = $this->total_filtered;

        return $this->getData();
    }

    public function getData()
    {
        $data = parent::getData();
        if (isset($data['aColumns']['internal_name'], $data['aColumns']['title']) && $this->recordCells && count($this->recordCells) === count($data['aRows'])) {
            unset($data['aColumns']['internal_name']);
        } else {
            unset($data['records']);
        }

        return $data;
    }

    /**
     * Registers the page columns and lets plugins extend them via admin_pages_table.
     *
     * @return void
     */
    private function addTableHeader()
    {

        $this->addColumn('bulkactions', $this->bulkHeader());
        $this->addColumn('internal_name', __('Internal name'));
        $this->addColumn('title', __('Title'));
        $this->addColumn('order', _x('Order', 'sort position'));

        $dummy = &$this;
        osc_run_hook('admin_pages_table', $dummy);
    }

    /**
     * The place in the order with its Up and Down controls.
     *
     * @param array<string,mixed> $page
     * @param string              $title Escaped.
     */
    private function orderCell(array $page, string $title): string
    {
        $theme = AdminThemes::getInstance();
        if (!$theme->supports('record-rows')) {
            return '<div class="order-box">' . $page['i_order'] . ' <img class="up" onclick="order_up('
                . $page['pk_i_id'] . ')" src="' . osc_current_admin_theme_url('images/arrow_up.png') . '" alt="'
                . __('Up') . '" title="' . __('Up') . '" />  <img class="down" onclick="order_down('
                . $page['pk_i_id'] . ')" src="' . osc_current_admin_theme_url('images/arrow_down.png') . '" alt="'
                . __('Down') . '" title="' . __('Down') . '" /></div>';
        }

        $html  = '<div class="order-box">' . (int) $page['i_order'];
        $place = $this->start + count($this->aRows);
        foreach (['up' => __('Up'), 'down' => __('Down')] as $key => $label) {
            $edge  = $place === ($key === 'up' ? 0 : $this->total - 1);
            $html .= '<button type="button" class="osc-page-order' . $theme->classFor('button') . '" data-tone="icon" data-order="' . $key
                . '" aria-label="' . osc_esc_html($label) . ' · ' . $title . '" onclick="order_' . $key
                . '(' . (int) $page['pk_i_id'] . ')"' . ($edge ? ' disabled' : '') . '>'
                . '<i class="bi bi-arrow-' . $key . '" aria-hidden="true"></i></button>';
        }

        return $html . '</div>';
    }

    /**
     * Formats each page into table cells, preferring the current user's locale for the title.
     *
     * @param array<int,array<string,mixed>> $pages
     *
     * @return void
     */
    private function processData($pages)
    {
        if (!empty($pages)) {
            $prefLocale = osc_current_user_locale();
            foreach ($pages as $aRow) {
                $row     = array();
                $content = array();

                if (isset($aRow['locale'][$prefLocale]) && !empty($aRow['locale'][$prefLocale]['s_title'])) {
                    $content = $aRow['locale'][$prefLocale];
                } else {
                    $content = current($aRow['locale']);
                }

                // -- options --
                $options = array();
                View::getInstance()->_exportVariableToView('page', $aRow);
                $options[] = '<a href="' . osc_static_page_url() . '" target="_blank">' . __('View page') . '</a>';
                // A Page builder page opens its block editor; its form stays one link away.
                $formUrl = osc_admin_base_url(true) . '?page=pages&action=edit&id=' . (int) $aRow['pk_i_id'];
                $editUrl = $formUrl;
                if (PageBlocks::isBuilderMeta((string) ($aRow['s_meta'] ?? ''))) {
                    $editUrl = PageBlocks::editUrl((int) $aRow['pk_i_id']);
                    $options[] = '<a href="' . osc_esc_html($editUrl) . '">' . __('Edit') . '</a>';
                    $options[] = '<a href="' . osc_esc_html($formUrl) . '">' . __('Page settings') . '</a>';
                } else {
                    $options[] = '<a href="' . osc_esc_html($formUrl) . '">' . __('Edit') . '</a>';
                }
                if (!$aRow['b_indelible']) {
                    $options[] = '<a onclick="return delete_dialog(\'' . $aRow['pk_i_id'] . '\');" href="'
                        . osc_admin_base_url(true) . '?page=pages&amp;action=delete&amp;id=' . $aRow['pk_i_id']
                        . '&amp;' . osc_csrf_token_url() . '">' . __('Delete') . '</a>';
                }

                $auxOptions = '<ul>' . PHP_EOL;
                foreach ($options as $actual) {
                    $auxOptions .= '<li>' . $actual . '</li>' . PHP_EOL;
                }
                $actions = '<div class="actions">' . $auxOptions . '</div>' . PHP_EOL;

                $row['bulkactions']   = $this->bulkCheckbox($aRow['pk_i_id'], $aRow['s_internal_name']);
                $row['internal_name'] = osc_esc_html($aRow['s_internal_name']) . $actions;
                $row['title']         = osc_esc_html($content['s_title']);
                $row['order']         = $this->orderCell($aRow, trim($row['title']) !== '' ? $row['title'] : osc_esc_html($aRow['s_internal_name']));

                $stock = $row;
                $row = osc_apply_filter('pages_processing_row', $row, $aRow);
                if (AdminThemes::getInstance()->supports('record-rows') && !array_diff_assoc($stock, $row)) {
                    $slug = osc_esc_html($aRow['s_internal_name']);
                    $title = trim($row['title']) !== '' ? $row['title'] : $slug;
                    $this->addRecord('title', [
                        'title' => $title, 'url' => $editUrl, 'meta' => $slug === $title ? '' : $slug, 'after' => $actions,
                    ]);
                }

                $this->addRow($row);
                $this->rawRows[] = $aRow;
            }
        }
    }

}

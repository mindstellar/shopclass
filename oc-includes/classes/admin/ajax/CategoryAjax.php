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

namespace mindstellar\admin\ajax;

use Category;
use mindstellar\category\CategoryQuery;
use mindstellar\category\CategoryService;
use mindstellar\category\CategoryStore;
use mindstellar\exception\InvalidException;
use mindstellar\exception\RefusedException;
use mindstellar\seo\ListingTypeMap;
use mindstellar\seo\ListingTypes;
use mindstellar\utility\AjaxResponse;
use OSCLocale;
use Params;
use RuntimeException;
use Session;

/**
 * The Categories screen: the edit frame, move, enable, delete and save.
 */
final class CategoryAjax extends AjaxHandler
{
    public function editIframe(): void
    {
        $tree = CategoryStore::tree();
        $id   = Params::getParamInt('id');
        if ($id <= 0) {
            // A new category: the same form, empty, saved by editPost() as a create. It starts from
            // the parent's expiry and price setting.
            $parentId = Params::getParamInt('parent_id');
            $parentId = $parentId > 0 && $tree->exists($parentId) ? $parentId : 0;
            $inherit  = $parentId > 0 ? ((new CategoryQuery())->rows($parentId)[0] ?? false) : false;
            $this->controller->_exportVariableToView(
                'category',
                array(
                    'pk_i_id'           => '',
                    'fk_i_parent_id'    => $parentId > 0 ? $parentId : null,
                    'i_expiration_days' => is_array($inherit) ? (int) $inherit['i_expiration_days'] : 0,
                    'b_price_enabled'   => is_array($inherit) ? (int) $inherit['b_price_enabled'] : 1,
                    'locale'            => array(),
                )
            );
            $this->controller->_exportVariableToView('has_subcategories', false);
            $this->controller->_exportVariableToView('subcategory_count', 0);
            $this->controller->_exportVariableToView('parent', $this->parentInfo($parentId));
            $this->controller->_exportVariableToView('languages', OSCLocale::getInstance()->listAllEnabled());
            $this->exportListingType(0, $parentId, $tree);
            $this->controller->doView('categories/iframe.php');

            return;
        }
        $category = Category::getInstance()->findByPrimaryKey($id, 'all');
        $this->controller->_exportVariableToView('category', $category);
        $this->controller->_exportVariableToView('has_subcategories', count($tree->children($id)) > 0);
        $this->controller->_exportVariableToView('subcategory_count', max(0, count($tree->subtree($id)) - 1));
        $this->controller->_exportVariableToView('parent', $this->parentInfo((int) $tree->parent($id)));
        $this->controller->_exportVariableToView('languages', OSCLocale::getInstance()->listAllEnabled());
        $this->exportListingType($id, (int) $tree->parent($id), $tree);
        $this->controller->doView('categories/iframe.php');
    }

    /**
     * What the drawer's listing type select needs: the category's own type, and the label of
     * the one it takes when it has none (its parent's, or the site default at the top).
     */
    private function exportListingType(int $id, int $parentId, \mindstellar\category\CategoryTree $tree): void
    {
        $known = ListingTypes::forRequest()->options();
        $map   = ListingTypeMap::load();
        $own   = $map->overrides()[$id] ?? '';
        $taken = $parentId > 0 ? $map->typeFor($parentId, $tree, $known) : $map->siteDefault($known);
        $this->controller->_exportVariableToView('listing_type', $own);
        $this->controller->_exportVariableToView('listing_type_inherited', $known[$taken] ?? '');
    }

    /**
     * Store a category's listing type ('' removes it). With $clearBelow the overrides in its
     * subcategories go, so they inherit.
     */
    private function saveListingType(int $id, string $type, bool $clearBelow): void
    {
        $tree      = CategoryStore::tree();
        $overrides = ListingTypeMap::load()->overrides();
        if ($type === '') {
            unset($overrides[$id]);
        } else {
            $overrides[$id] = $type;
        }
        if ($clearBelow) {
            foreach ($tree->subtree($id) as $below) {
                if ($below !== $id) {
                    unset($overrides[$below]);
                }
            }
        }
        // A type whose plugin is off stays stored, so turning the plugin back on restores it.
        $known = ListingTypes::forRequest()->options() + array_fill_keys(array_values($overrides), '');
        ListingTypeMap::save($overrides, $tree, $known);
    }

    /**
     * The parent's id and name for the drawer, or null for the top level.
     *
     * @return array{id:int,name:string}|null
     */
    private function parentInfo(int $parentId): ?array
    {
        if ($parentId <= 0) {
            return null;
        }
        $row = Category::getInstance()->findByPrimaryKey($parentId);

        return array('id' => $parentId, 'name' => is_array($row) ? (string) ($row['s_name'] ?? '') : '');
    }

    public function enable(): void
    {
        $id      = Params::getParamInt('id');
        $enabled = (Params::getParam('enabled') != '') ? Params::getParam('enabled') : 0;
        $tree    = CategoryStore::tree();

        if (!$tree->exists($id)) {
            AjaxResponse::json(array('error' => sprintf(__('No category with id %d exists'), $id)));

            return;
        }
        $aCategory = array('pk_i_id' => $id, 'fk_i_parent_id' => $tree->parent($id));

        $affected = CategoryService::make()->setEnabled($id, (bool) $enabled, $aCategory);
        if ($affected === null) {
            AjaxResponse::json(array('error' => __('Parent category is disabled, you can not enable that category')));

            return;
        }
        if ($aCategory['fk_i_parent_id'] == '') {
            $result = array('ok' => $enabled
                ? __('The category as well as its subcategories have been enabled')
                : __('The category as well as its subcategories have been disabled'));
        } else {
            $result = array('ok' => $enabled
                ? __('The subcategory has been enabled')
                : __('The subcategory has been disabled'));
        }
        $result['affectedIds'] = array_map(static fn (int $affectedId): array => array('id' => $affectedId), $affected);
        AjaxResponse::json($result);
    }

    public function delete(): void
    {
        try {
            $result = CategoryService::make()->delete(Params::getParamInt('id')) === 'queued'
                ? array('ok' => __('The category is too large to delete at once. It has been hidden and is being emptied in the background.'), 'queued' => true)
                : array('ok' => __('The categories have been deleted'), 'queued' => false);
        } catch (RefusedException | RuntimeException $e) {
            $result = array('error' => __('It could not be deleted. Reload and try again.'));
        }

        AjaxResponse::json($result);
    }

    /** Move a category under a parent (0 = top level) at a position among its siblings. */
    public function move(): void
    {
        $parent = Params::getParamInt('parent_id');
        try {
            CategoryService::make()->move(Params::getParamInt('id'), $parent > 0 ? $parent : null, Params::getParamInt('position'));
        } catch (RefusedException $e) {
            AjaxResponse::json(self::refusal($e));

            return;
        } catch (RuntimeException $e) {
            AjaxResponse::json(array('error' => __('The change could not be saved. Reload and try again.')));

            return;
        }

        AjaxResponse::json(array('ok' => true, 'message' => __('Moved.')));
    }

    /** Enable, disable, delete, move or set the expiry of several categories at once. */
    public function bulk(): void
    {
        $ids = self::ids();
        if ($ids === array()) {
            AjaxResponse::json(array('error' => __('No such category.'), 'field' => '/ids'));

            return;
        }
        $do   = Params::getParamString('do');
        $args = array(
            'parent'          => Params::getParamInt('parent_id'),
            'position'        => Params::getParamInt('position'),
            'days'            => Params::getParamInt('days'),
            'newDates'        => Params::getParamString('expiry_listings') === 'new',
            'toSubcategories' => Params::getParamBool('to_subcategories'),
        );
        try {
            $result = CategoryService::make()->bulk($do, $ids, $args);
        } catch (RefusedException $e) {
            AjaxResponse::json(self::refusal($e));

            return;
        } catch (RuntimeException $e) {
            AjaxResponse::json(array('error' => __('The change could not be saved. Reload and try again.')));

            return;
        }

        AjaxResponse::json(array('ok' => true) + $result + array('message' => self::bulkMessage($do, $result, $args['newDates'])));
    }

    /** What deleting these categories would remove. */
    public function deletePreview(): void
    {
        AjaxResponse::json(CategoryService::make()->deletePreview(self::ids()));
    }

    /** How many listings a new expiry would reach, and how many would end at once. */
    public function expiryPreview(): void
    {
        $days = max(0, Params::getParamInt('days'));
        AjaxResponse::json(CategoryService::make()->expiryPreview(self::ids(), $days, Params::getParamBool('to_subcategories')));
    }

    public function editPost(): void
    {
        $id     = Params::getParamInt('id');
        $fields = array(
            'i_expiration_days' => Params::getParamString('i_expiration_days'),
            'b_price_enabled'   => (Params::getParam('b_price_enabled') != '') ? 1 : 0,
        );
        // A form without the picture field leaves the picture alone.
        if (Params::existParam('s_icon')) {
            $fields['s_icon'] = Params::getParamString('s_icon');
        }
        // A form without the field leaves the type alone; an unknown type is refused.
        $type = Params::existParam('listing_type') ? Params::getParamString('listing_type') : null;
        if ($type !== null && $type !== '' && !ListingTypes::forRequest()->has($type)) {
            AjaxResponse::json(array('error' => 3, 'msg' => __('Unknown listing type.'), 'field' => '/listing_type'));

            return;
        }
        $descriptions = array();
        foreach (Params::getParamsAsArray() as $k => $v) {
            if (is_string($v) && preg_match('|(.+?)#(.+)|', (string) $k, $m)) {
                $descriptions[$m[1]][$m[2]] = $v;
            }
        }

        if ($id <= 0) {
            AjaxResponse::json($this->create($fields, $descriptions, Params::getParamInt('parent_id'), $type));

            return;
        }
        $before = (int) CategoryStore::tree()->parent($id);
        try {
            $saved = CategoryService::make()->save(
                $id,
                Params::getParamString('parent_id') !== '' ? Params::getParamInt('parent_id') : null,
                $fields,
                $descriptions,
                Params::getParamInt('apply_changes_to_subcategories') === 1,
                Params::getParamString('expiry_listings') === 'new'
            );
        } catch (RefusedException $e) {
            $parent = (int) CategoryStore::tree()->parent($id);
            AjaxResponse::json($e instanceof InvalidException && $e->pointer() !== '/parent_id'
                ? array('error' => 3, 'msg' => $e->getMessage(), 'parent_id' => $parent, 'moved' => $parent !== $before)
                : array('error' => 3, 'msg' => $e->getMessage(), 'field' => '/parent_id'));

            return;
        } catch (RuntimeException) {
            $parent = (int) CategoryStore::tree()->parent($id);
            AjaxResponse::json(array('error' => 2, 'msg' => __('The change could not be saved. Reload and try again.'), 'parent_id' => $parent, 'moved' => $parent !== $before));

            return;
        }

        if ($type !== null && $saved['outcome'] === CategoryService::SAVE_OK) {
            $this->saveListingType($id, $type, Params::getParamInt('apply_changes_to_subcategories') === 1);
        }

        AjaxResponse::json(array(
            'error'     => $saved['outcome'],
            'msg'       => match ($saved['outcome']) {
                CategoryService::SAVE_OK          => __('Category updated'),
                CategoryService::SAVE_NO_NAME     => __('Sorry, including at least a title is mandatory'),
                default                           => __('The change could not be saved. Reload and try again.'),
            },
            'text'      => ($descriptions[osc_language()]['s_name'] ?? '') !== '' ? $descriptions[osc_language()]['s_name'] : null,
            'parent_id' => (int) CategoryStore::tree()->parent($id),
            'moved'     => $saved['moved'],
        ));
    }

    /**
     * Create a category from the drawer, under $parentId (0 = top level), with the names typed
     * there. The slug comes from the name, so no placeholder row is ever written.
     *
     * @param array<string,mixed>               $fields
     * @param array<string,array<string,mixed>> $descriptions
     * @param string|null                       $type         the listing type, null to leave it unset
     *
     * @return array<string,mixed>
     */
    private function create(array $fields, array $descriptions, int $parentId = 0, ?string $type = null): array
    {
        if (!CategoryService::titled($descriptions)) {
            return array('error' => 1, 'msg' => __('Sorry, including at least a title is mandatory'));
        }
        // A language left blank gets no row; the editor can fill it in later.
        $descriptions = array_filter($descriptions, static fn (array $d): bool => ($d['s_name'] ?? '') !== '');
        foreach ($descriptions as $locale => $d) {
            unset($descriptions[$locale]['s_slug']);
        }
        try {
            $id = CategoryService::make()->create(
                $parentId > 0 ? $parentId : null,
                array('i_expiration_days' => (int) $fields['i_expiration_days'], 'b_price_enabled' => (int) $fields['b_price_enabled'], 's_icon' => $fields['s_icon'] ?? ''),
                $descriptions,
                true,
                $parentId <= 0
            );
        } catch (RefusedException $e) {
            $refusal = self::refusal($e);

            return array('error' => 2, 'msg' => $refusal['error']) + array_intersect_key($refusal, array('field' => 1));
        } catch (RuntimeException $e) {
            return array('error' => 2, 'msg' => __('The change could not be saved. Reload and try again.'));
        }
        if ($type !== null && $type !== '') {
            $this->saveListingType((int) $id, $type, false);
        }
        $msg = __('A new category has been added');
        osc_add_flash_ok_message($msg, 'admin');
        // The screen reloads on this reply, and a flash only reaches the next page in its cookie.
        Session::getInstance()->_flushFlashMessages();

        return array('error' => 0, 'msg' => $msg, 'created' => true, 'id' => $id);
    }

    /**
     * The posted category ids: whole numbers above 0 only.
     *
     * @return int[]
     */
    private static function ids(): array
    {
        return array_values(array_filter(array_map('intval', Params::getParamArray('ids')), static fn (int $id): bool => $id > 0));
    }

    /**
     * @return array{error:string,field?:string}
     */
    private static function refusal(RefusedException $e): array
    {
        return $e instanceof InvalidException
            ? array('error' => $e->getMessage(), 'field' => $e->pointer())
            : array('error' => $e->getMessage());
    }

    /**
     * @param array{done:int[],failed:array<int,string>,queued:int[]} $result
     */
    private static function bulkMessage(string $do, array $result, bool $newDates): string
    {
        $done   = count($result['done']);
        $queued = count($result['queued']);

        return match ($do) {
            'enable'  => sprintf(_n('%d category enabled.', '%d categories enabled.', $done), $done),
            'disable' => sprintf(_n('%d category disabled.', '%d categories disabled.', $done), $done),
            'move'    => __('Moved.'),
            'delete'  => $queued > 0
                ? sprintf(_n('%d category is being deleted in the background.', '%d categories are being deleted in the background.', $queued), $queued)
                : sprintf(_n('%d category deleted.', '%d categories deleted.', $done), $done),
            default   => $queued > 0
                ? __('Listings are getting new end dates in the background.')
                : ($newDates ? __('Expiry saved. Listings get new end dates.') : __('Expiry saved. Listings keep their end dates.')),
        };
    }
}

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

namespace mindstellar\api\controller;

use mindstellar\api\ApiCall;
use mindstellar\api\ApiServices;
use mindstellar\api\ProblemException;
use mindstellar\api\read\CategoryCatalog;
use mindstellar\api\read\Page;
use mindstellar\api\Response;
use mindstellar\api\serializer\CategorySerializer;
use mindstellar\api\serializer\CustomFieldSerializer;
use mindstellar\category\CategoryPicture;

/**
 * `GET /categories`, `GET /categories/{category}` (id or slug) and `GET /custom-fields`.
 * Categories come from core's cached tree; only a category's custom fields cost a query.
 */
final class CategoriesController
{
    private CategorySerializer $serializer;

    public function __construct(private ApiServices $api)
    {
        $this->serializer = new CategorySerializer($api->extensions(), new CustomFieldSerializer());
    }

    /**
     * GET /categories; `include=cover` adds each category's cover: its picture, else the newest
     * listing's photo. `roots` keeps the flat list to the top level.
     */
    public function index(ApiCall $call): Response
    {
        $request = $call->request();
        $context = $this->api->context($request, $call->credential(), 'category', CategorySerializer::MEMBERS, CategorySerializer::INCLUDES);
        $catalog = CategoryCatalog::fromSite();
        $tree    = $request->queryBool('tree');
        $roots   = !$tree && $request->queryBool('roots');
        $covers  = null;
        if ($context->includes('cover') && $context->wants('cover')) {
            $listings = $this->api->listingSerializer();
            $chosen   = CategoryPicture::ofCategories($catalog->all());
            $photos   = array_diff_key($catalog->covers(), $chosen);
            if ($roots) {
                $top    = array_flip($catalog->childIds(0));
                $photos = array_intersect_key($photos, $top);
                $chosen = array_intersect_key($chosen, $top);
            }
            $covers = array_map(static fn (array $photo): array => $listings->photos([$photo])[0], $photos);
            foreach ($chosen as $id => $picture) {
                $covers[$id] = $picture + ['original' => null];
            }
        }

        return Page::whole($tree
            ? $this->serializer->tree($catalog, $context, 0, $covers)
            : $this->serializer->flat($catalog, $context, $covers, $roots), $this->api->links(), $call);
    }

    public function show(ApiCall $call): Response
    {
        $context  = $this->api->context($call->request(), $call->credential(), 'category', CategorySerializer::MEMBERS);
        $category = ProblemException::found(CategoryCatalog::fromSite()->lookup((string) ($call->arg('category') ?? ''), $context->locale()), 'category');
        $fields   = $this->api->fieldService()->forCategory((int) $category['pk_i_id']);

        return Response::ok($this->serializer->one($category, $context, $fields));
    }

    public function fields(ApiCall $call): Response
    {
        $request = $call->request();
        $locale = $this->api->locale($request);
        $asked  = $request->queryString('category');
        if ($asked === '') {
            $fields = $this->api->fieldService()->all();
        } else {
            $fields = $this->api->fieldService()->forCategory(CategoryCatalog::fromSite()->resolve([$asked], $locale)[0]);
        }
        $serializer = new CustomFieldSerializer();

        return Page::whole(array_map(static fn (array $f): array => $serializer->definition($f, $locale), $fields), $this->api->links(), $call);
    }
}

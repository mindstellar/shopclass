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

namespace mindstellar\seo;

/**
 * A page's JSON-LD: the `@graph` from the nodes it is given, and the script tag that carries it.
 * It reads nothing from the request.
 *
 * @phpstan-type Site array{name:string,url:string,language:string,search:string,logo?:string}
 * @phpstan-type Crumb array{label:string,url:string}
 */
final class StructuredData
{
    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param ?array<string,mixed> $listing     the listing's node, from ListingTypes::build()
     * @param list<Crumb>          $breadcrumbs a trail of fewer than two steps is left out
     * @param ?Site                $site        home page only; `search` is a URL template holding {search_term_string}
     *
     * @return list<array<string,mixed>>
     */
    public function graph(?array $listing = null, array $breadcrumbs = [], ?array $site = null): array
    {
        $graph = [];
        if ($site !== null) {
            $graph[] = $this->website($site);
            $graph[] = $this->organization($site);
        }
        if ($listing !== null) {
            $graph[] = $listing;
        }
        $crumbs = $this->breadcrumbs($breadcrumbs);
        if ($crumbs !== null) {
            $graph[] = $crumbs;
        }

        return $graph;
    }

    /**
     * The script tag, or an empty string when there is nothing to say or it cannot be encoded.
     * Tag, ampersand and quote characters are escaped, so a listing's text cannot close the script.
     *
     * @param list<array<string,mixed>> $graph
     */
    public function script(array $graph): string
    {
        if ($graph === []) {
            return '';
        }
        $json = json_encode(['@context' => 'https://schema.org', '@graph' => $graph], self::FLAGS);

        return $json === false ? '' : '<script type="application/ld+json">' . $json . '</script>';
    }

    /**
     * @param Site $site
     *
     * @return array<string,mixed>
     */
    private function website(array $site): array
    {
        return [
            '@type'           => 'WebSite',
            '@id'             => $site['url'] . '#website',
            'name'            => $site['name'],
            'url'             => $site['url'],
            'inLanguage'      => $site['language'],
            'potentialAction' => [
                '@type'       => 'SearchAction',
                'target'      => ['@type' => 'EntryPoint', 'urlTemplate' => $site['search']],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    /**
     * @param Site $site
     *
     * @return array<string,mixed>
     */
    private function organization(array $site): array
    {
        $node = ['@type' => 'Organization', '@id' => $site['url'] . '#organization', 'name' => $site['name'], 'url' => $site['url']];
        if (($site['logo'] ?? '') !== '') {
            $node['logo'] = $site['logo'];
        }

        return $node;
    }

    /**
     * @param list<Crumb> $crumbs
     *
     * @return array<string,mixed>|null
     */
    private function breadcrumbs(array $crumbs): ?array
    {
        $items = [];
        foreach ($crumbs as $crumb) {
            if ($crumb['label'] === '' || $crumb['url'] === '') {
                continue;
            }
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $crumb['label'], 'item' => $crumb['url']];
        }

        return count($items) < 2 ? null : ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
}

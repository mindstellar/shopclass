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
 * A page's JSON-LD: the `@graph` from the facts it is given, and the script tag that carries it.
 * It reads nothing from the request.
 */
final class StructuredData
{
    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private ListingTypes $types)
    {
    }

    /**
     * @param ?string                                         $typeId      the listing's type, with $facts
     * @param array<int,array{label:string,url:string}>       $breadcrumbs
     * @param ?array{name:string,url:string,language:string,search:string,logo?:string} $site home page only; `search` is a URL template holding {search_term_string}
     *
     * @return list<array<string,mixed>>
     */
    public function graph(?string $typeId = null, ?ListingFacts $facts = null, array $breadcrumbs = [], ?array $site = null): array
    {
        $graph = [];
        if ($site !== null) {
            $graph[] = $this->website($site);
            $graph[] = $this->organization($site);
        }
        if ($typeId !== null && $facts !== null && $typeId !== 'none') {
            $node = $this->types->build($typeId, $facts);
            if ($node !== null) {
                $graph[] = $node;
            }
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
     * @param array{name:string,url:string,language:string,search:string,logo?:string} $site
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
     * @param array{name:string,url:string,language:string,search:string,logo?:string} $site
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
     * @param array<int,array{label:string,url:string}> $crumbs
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

        return $items === [] ? null : ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
}

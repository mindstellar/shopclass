<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * ListingTypes: the core options, plugin types added on `seo_listing_types` (a core id or a bad
 * id is refused, a failing builder prints nothing), and one phone rule for the page's structured
 * data and the REST view. DB-free. Usage: php tests/unit/content/listing-types.php
 */

require_once __DIR__ . '/../../lib/api-boot.php';

use mindstellar\api\read\CategoryCatalog;
use mindstellar\api\read\ListingRelations;
use mindstellar\api\serializer\CustomFieldSerializer;
use mindstellar\api\serializer\ExtensionMembers;
use mindstellar\api\serializer\Extensions;
use mindstellar\api\serializer\ListingSerializer;
use mindstellar\api\serializer\ViewContext;
use mindstellar\apikey\Credential;
use mindstellar\listing\ListingPolicy;
use mindstellar\seo\ListingFacts;
use mindstellar\seo\ListingTypes;
use mindstellar\seo\StructuredData;

ini_set('error_log', '/dev/null');

$facts = new ListingFacts(9, 3, 'Red van', 'Runs well.', 'https://s.test/item-9', telephone: '+49 30 1');

harness_section('core options');
$core = (new ListingTypes())->options();
pin('core ids in order', ['product', 'local_business', 'sports_activity_location', 'place', 'event', 'organization', 'none'], array_keys($core));
pin('plain labels', 'Shop product', $core['product']);

harness_section('core nodes');
$core = new ListingTypes();
$priced = static fn (array $over = []): ListingFacts => new ListingFacts(...$over + ['id' => 9, 'categoryId' => 3, 'title' => 'Red van', 'description' => 'Runs well.', 'url' => 'https://s.test/item-9', 'priceMinor' => 12500, 'currency' => 'EUR']);
pin('a price without a currency gives no Product', null, $core->build('product', $priced(['currency' => ''])));
pin('a price with one does', 'EUR', $core->build('product', $priced())['offers']['priceCurrency'] ?? null);
pin('an event without a date gives no node', null, $core->build('event', $priced()));
pin('an event with a date has its start', '2026-01-01', $core->build('event', $priced(['dates' => [['type' => 'DATE', 'from' => 1767225600, 'to' => null]]]))['startDate'] ?? null);
pin('an organization carries the phone it is given', '+49 30 1', $core->build('organization', $facts)['telephone'] ?? null);

harness_section('plugin types');
$build = static fn (ListingFacts $f): array => ['@type' => 'JobPosting', '@context' => 'x', 'title' => $f->title];
osc_add_hook('seo_listing_types', static function (object $event) use ($build): void {
    $event->add('job_posting', 'Job', $build);
    $event->add('product', 'Hijack', static fn (): array => ['@type' => 'Thing']);
    $event->add('Bad Id', 'Bad', $build);
    $event->add('x', 'Too short', $build);
    $event->add('job_posting', 'Again', static fn (): array => ['@type' => 'Other']);
    $event->add('broken', '  ', static function (): array {
        throw new RuntimeException('boom');
    });
    $event->add('quiet', 'Quiet', static fn (): ?array => null);
});
ListingTypes::forget();
$types = ListingTypes::forRequest();
pin('plugin ids follow the core ones; bad and core ids are refused', ['product', 'local_business', 'sports_activity_location', 'place', 'event', 'organization', 'none', 'job_posting', 'broken', 'quiet'], array_keys($types->options()));
pin('the label comes from the plugin; a blank one is the id', ['Job', 'broken'], [$types->options()['job_posting'], $types->options()['broken']]);
check('has() knows core and plugin ids only', $types->has('place') && $types->has('job_posting') && !$types->has('Bad Id'));
pin('a plugin node is used, without @context', ['@type' => 'JobPosting', 'title' => 'Red van'], $types->build('job_posting', $facts));
pin('the core product is not replaced', null, $types->build('product', $facts));
pin('a builder that throws prints nothing', null, $types->build('broken', $facts));
pin('a builder that returns null prints nothing', null, $types->build('quiet', $facts));
$graph = (new StructuredData())->graph($types->build('job_posting', $facts));
pin('the graph carries the plugin node', ['JobPosting'], array_column($graph, '@type'));

harness_section('the kept list');
$loaded = new ReflectionProperty(Plugins::class, 'loaded');
$was    = $loaded->getValue();
$loaded->setValue(null, true);
ListingTypes::forget();
$first = ListingTypes::forRequest()->options();
osc_add_hook('seo_listing_types', static function (object $event): void {
    $event->add('late_type', 'Late', static fn (): ?array => null);
});
pin('once plugins are loaded the list is kept', false, isset(ListingTypes::forRequest()->options()['late_type']));
ListingTypes::forget();
pin('forget() makes the next request read it again', 'Late', ListingTypes::forRequest()->options()['late_type'] ?? null);
check('and the earlier list had no late type', !isset($first['late_type']));
$loaded->setValue(null, $was);
ListingTypes::forget();

harness_section('the phone rule');
$now  = 1_800_000_000;
$live = ['pk_i_id' => '42', 'fk_i_user_id' => '7', 'fk_i_category_id' => '2', 'dt_pub_date' => '2026-10-03 14:00:00', 'dt_mod_date' => null,
    'i_price' => '1000000', 'fk_c_currency_code' => 'EUR', 's_contact_name' => 'Ana', 's_contact_email' => 'a@example.test',
    's_contact_phone' => '+49 30 1234', 'b_premium' => '1', 'b_enabled' => '1', 'b_active' => '1', 'b_spam' => '0', 'b_show_email' => '1',
    'dt_expiration' => '2099-01-01 00:00:00', 's_title' => 'Red car', 's_description' => 'x',
    'locale' => ['en_US' => ['s_title' => 'Red car', 's_description' => 'x']]];
$expired = ['b_premium' => '0', 'dt_expiration' => '2020-01-01 00:00:00'] + $live;
pin('open listing', true, ListingPolicy::phoneIsPublic($live, false, false, false, $now));
pin('expired drops the phone', false, ListingPolicy::phoneIsPublic($expired, false, false, false, $now));
pin('sign-in only drops it for a guest', false, ListingPolicy::phoneIsPublic($live, false, true, false, $now));
pin('sign-in only keeps it for a user', true, ListingPolicy::phoneIsPublic($live, false, true, true, $now));
pin('hide-phone drops it', false, ListingPolicy::phoneIsPublic($live, true, false, false, $now));

$catalog   = new CategoryCatalog([['pk_i_id' => '2', 'fk_i_parent_id' => null, 'i_position' => '0', 'i_num_items' => '1', 'b_price_enabled' => '1', 's_name' => 'Cars', 's_slug' => 'cars', 's_description' => '',
    'locale' => ['en_US' => ['s_name' => 'Cars', 's_slug' => 'cars', 's_description' => '']]]]);
$relations = new ListingRelations($catalog, [], [], [], ['EUR' => ['pk_c_code' => 'EUR', 's_name' => 'Euro', 's_description' => '€']]);
$guest     = Credential::anonymous(['listings:read']);
$rest      = static function (array $item, bool $hide, bool $signIn) use ($relations, $guest, $now): ?string {
    $s = new ListingSerializer(new TestLinks(), new Extensions(new ExtensionMembers(), static function (): void {
    }), new CustomFieldSerializer(), $hide, false, $signIn);

    return $s->one($item, $relations, new ViewContext($guest, 'en_US'), $now)['contact']['phone'];
};
foreach ([['open', $live, false, false], ['expired', $expired, false, false], ['sign-in only', $live, false, true], ['hide-phone', $live, true, false]] as [$name, $item, $hide, $signIn]) {
    $public = ListingPolicy::phoneIsPublic($item, $hide, $signIn, false, $now);
    pin("REST view agrees with the rule: $name", $public ? '+49 30 1234' : null, $rest($item, $hide, $signIn));
}

exit(harness_result());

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

/**
 * The listings table with status tabs: approval and payment queues, actions and plugin filters.
 * Usage: php tests/unit/listing/admin-listing-tabs.php
 */

use mindstellar\listing\ListingOffReasons;
use mindstellar\moderation\ListingApproval;

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$db = api_admin_boot('osc_admin_listing_tabs');
$locale = seed_locale($db);
seed_currency($db);
seed_country($db, 'US', 'United States');
$category = seed_category($db, 'Clothing', null, $locale);
$seller = seed_user($db, 'ben', 'ben@example.test');
$blocked = seed_item($db, $category, $seller, 'Blocked coat with a very long title and a belt');
$pending = seed_item($db, $category, $seller, 'Pending coat');
$enabled = seed_item($db, $category, $seller, 'Enabled coat');
$other = seed_item($db, $category, $seller, 'Another page');

$db->query('UPDATE ' . DB_TABLE_PREFIX . "t_item SET b_enabled = 0 WHERE pk_i_id IN ($blocked, $pending, $other)");
ListingApproval::await($pending);
ListingApproval::await($enabled, ListingApproval::VALIDATE);
ListingApproval::await($other, ListingApproval::EDIT);
harness_section('the listings table');
require_once __DIR__ . '/../../lib/admin-shell.php';

foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => $locale, 'currency' => 'USD'] as $key => $value) {
    osc_set_preference($key, $value);
}
osc_reset_preferences();
test_sign_in_admin(api_admin_seed_admin($db, 'owner'));

$p = DB_TABLE_PREFIX;
$unpaid = seed_item($db, $category, $seller, 'Held for payment', enabled: 0);
$spam = seed_item($db, $category, $seller, 'Spam coat', enabled: 0);
$db->query("UPDATE {$p}t_item SET b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = $unpaid");
$db->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $spam");
ListingApproval::await($unpaid);
ListingApproval::await($spam);

$closed       = seed_category($db, 'Closed', null, $locale, 0);
$withCategory = seed_item($db, $closed, $seller, 'Coat in a closed category', enabled: 0);
$withOwner    = seed_item($db, $category, seed_user($db, 'bob', 'bob@example.test', 1, 0), 'Coat of a blocked owner', enabled: 0);
$reported     = seed_item($db, $category, $seller, 'Reported coat', enabled: 0);
ListingOffReasons::block($reported, ListingOffReasons::REPORTS);
$refused = seed_item($db, $category, $seller, 'Coat a plugin refused', enabled: 0);
ListingOffReasons::refused($refused);

osc_add_filter('items_processing_row', static function (array $row, array $item) use ($other): array {
    if ((int) $item['pk_i_id'] === $other && $row['status'] === __('Waiting for approval')) {
        $row['status'] = '<em>Review requested</em>';
        $row['title'] = '<em>Custom title</em>';
    }

    return $row;
});

AdminThemes::getInstance()->declare([
    'features' => ['record-rows', 'full-titles', 'folded-columns', 'listing-tabs', 'filter-tabs'],
    'classes' => ['table' => 'my-table', 'status' => 'my-status'],
]);
// A theme's items/index.php sets these two before it requires Modern's.
$result = test_admin_request(static fn () => (new class () extends CAdminItems {
    public function doView($file)
    {
        $listingTable   = ['cell' => static fn (string $key, string $value): ?string => $key === 'user' ? '<i class="theme-cell"></i>' . $value : null];
        $listingDisplay = static function (string $status): void {
            echo '<div id="theme-display" data-status="' . $status . '"></div>';
        };
        require AdminThemes::fallbackPath() . $file;
    }
})->doModel(), 'items', '', query: ['status' => '']);
$html = test_html_xpath($result['html']);
$rowFor = static fn (int $id): string => "//table[contains(@class,'my-table')]//tr[.//input[@name='id[]' and @value='$id']]";
$action = static fn (int $id, string $label): bool => $html->evaluate('count(' . $rowFor($id) . "//a[text()='$label' and contains(@href,'value=ENABLE')])") === 1.0;
$views = "//div[contains(concat(' ',normalize-space(@class),' '),' osc-chips ')]/a";
foreach (['' => 'all', 'waiting' => 'waiting', 'live' => 'live', 'blocked' => 'blocked'] as $status => $key) {
    $where = $status === '' ? "not(contains(@href,'status='))" : "contains(@href,'status=$status')";
    pin("the $key tab shows the site total", (string) __get('statusCounts')[$key], $html->evaluate("string($views" . "[$where]/*[self::b or contains(@class,'osc-count')])"));
}
pin('Unpaid follows billing', (float) osc_billing_enabled(), $html->evaluate("count($views" . "[contains(@href,'status=unpaid')])"));
check('the full title is in the link before scripts run', $html->evaluate('count(' . $rowFor($blocked)
    . "//a[contains(@class,'osc-record')]/span[contains(.,'and a belt')])") === 1.0);
check('folded fields belong to the same link', $html->evaluate('count(' . $rowFor($blocked)
    . "//a[contains(@class,'osc-record')]//*[@data-column='date'])") === 1.0);
check('the theme adds to a cell', $html->evaluate('count(' . $rowFor($blocked) . "//i[contains(@class,'theme-cell')])") >= 1.0);
pin('the theme prints between the toolbar and the table', 1.0, $html->evaluate("count(//*[@id='theme-display' and @data-status='']/following-sibling::form[@id='datatablesForm'])"));
check('approval uses the enable action', $action($pending, 'Approve'));
check('an explicit block stays Unblock', $action($blocked, 'Unblock'));
check('unpaid keeps its payment action', $html->evaluate('count(' . $rowFor($unpaid) . "//a[contains(@href,'action=publish_free')])") === 1.0
    && !$action($unpaid, 'Approve'));
check('spam that waits for approval offers Approve', $action($spam, 'Approve'));
$awaits = static fn (int $id): bool => str_contains($html->evaluate('string(' . $rowFor($id) . '/@class)'), 'awaits-approval');
pin('only the rows that wait carry awaits-approval', [true, true, false, false], array_map($awaits, [$pending, $spam, $blocked, $withCategory]));
check('the pending row has a waiting class', str_contains($html->evaluate('string(' . $rowFor($pending) . '/@class)'), 'status-waiting'));
check('the approval row carries the waiting badge', $html->evaluate('count(' . $rowFor($pending) . "//span[@data-tone='waiting'])") === 1.0);
check('a changed title keeps its plugin markup', $html->evaluate('count(' . $rowFor($other) . "//em[text()='Custom title'])") === 1.0);
check('the status cell accepts the plugin value', $html->evaluate('count(' . $rowFor($other) . "//span[@data-tone='waiting']/em)") === 1.0);
$says = static fn (int $id, string $text): bool => str_contains($html->evaluate('string(' . $rowFor($id) . ')'), $text)
    && str_contains($html->evaluate('string(' . $rowFor($id) . '/@class)'), 'status-blocked');
$offer = static fn (int $id): array => array_map(
    static fn (DOMNode $a): string => trim($a->textContent),
    iterator_to_array($html->query($rowFor($id) . "//a[contains(@href,'value=ENABLE') or contains(@href,'value=DISABLE')]"))
);
pin('off with its category: the row says so and offers Block, not Unblock', [true, ['Block']], [$says($withCategory, 'Off: its category is switched off'), $offer($withCategory)]);
pin('off with its owner: the same', [true, ['Block']], [$says($withOwner, 'Off: the owner\'s account is not active'), $offer($withOwner)]);
pin('one a plugin refused reads as blocked, and offers Unblock and Block', [true, ['Unblock', 'Block']], [$says($refused, 'Blocked'), $offer($refused)]);
pin('hidden after reports: the row says so and offers Unblock', [true, ['Unblock']], [$says($reported, 'Hidden after reports'), $offer($reported)]);
pin('the list does not repeat the site mode on each row', 0, (int) $html->evaluate("count(//table//span[@data-tone='product'])"));

// The template defines customHead(), so only render it once in a process.
test_admin_request(static fn () => (new class () extends CAdminItems {
    public function doView($file)
    {
    }
})->doModel(), 'items', '', query: ['status' => 'waiting', 'sSearch' => 'coat', 'iDisplayLength' => '25']);
$urls = __get('statusUrls');
check('the approval tab keeps the search and page size', str_contains($urls['waiting'], 'status=waiting')
    && str_contains($urls['waiting'], 'sSearch=coat') && str_contains($urls['waiting'], 'iDisplayLength=25'));
check('All leaves the approval queue and keeps the search', !str_contains($urls[''], 'waiting') && str_contains($urls[''], 'sSearch=coat'));
check('the payment tab switches queues', !str_contains($urls['unpaid'], 'waiting') && str_contains($urls['unpaid'], 'status=unpaid'));

$queueIds = static function (int $id, array $queue): array {
    $table = new ItemsDataTable();
    $table->table(['itemId' => (string) $id] + $queue);

    return array_map('intval', array_column($table->rawRows(), 'pk_i_id'));
};
pin('search finds the pending ID in the queue', [$pending], $queueIds($pending, ['waiting' => '1']));
pin('ID search excludes approved listings from the approval queue', [], $queueIds($enabled, ['waiting' => '1']));
pin('waiting excludes blocked listings by ID', [], $queueIds($blocked, ['status' => 'waiting']));
pin('live excludes pending listings by ID', [], $queueIds($pending, ['status' => 'live']));
pin('blocked excludes pending listings by ID', [], $queueIds($pending, ['status' => 'blocked']));
pin('search finds the unpaid ID in the payment queue', [$unpaid], $queueIds($unpaid, ['status' => 'unpaid']));
pin('ID search excludes paid listings from the payment queue', [], $queueIds($enabled, ['status' => 'unpaid']));

osc_add_hook('admin_items_table', static function (ItemsDataTable $table): void {
    $table->removeColumn('expiration');
});
$custom = (new ItemsDataTable())->table([]);
check('a removed date column has no mobile sort link', !str_contains($custom['dateSorts'], 'data-column="expiration"'));
check('the remaining date keeps its sort link', str_contains($custom['dateSorts'], 'data-column="date"'));

exit(harness_result());

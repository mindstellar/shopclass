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
 * The email templates list searches with q before paging: by name, internal name and the subject
 * as shown, ignoring case; page links keep q; no match shows its own empty state.
 *
 * Usage: php tests/unit/mail/admin-email-search.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

final class AdminEmailsScreen extends CAdminEmails
{
    use StopsAtRedirect;
}

$db = scratchdb_session('osc_admin_email_search');
seed_locale($db);
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US'] as $name => $value) {
    osc_set_preference($name, $value);
}
test_sign_in_admin(seed_admin($db, 'ada'));
// Runs: the templates core installs, stored as the rows the list shows.
foreach (json_decode((string) file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/mail.json'), true)['template'] as $template) {
    if (!empty($template['s_internal_name'])) {
        seed_page($db, (string) $template['s_internal_name'], (string) $template['s_title'], 0, 1);
    }
}
scratchdb_forget_cache();

$list = static function (array $query): array {
    // The pager builds its links from the address, as a browser sends it.
    $_SERVER['QUERY_STRING'] = http_build_query(['page' => 'emails'] + $query + ['iDisplayLength' => '5']);
    $page = test_admin_request(static fn () => (new AdminEmailsScreen())->doModel(), 'emails', '', [], $query + ['iDisplayLength' => '5']);
    $view = View::newInstance()->_get('aEmails');
    $page['names'] = array_map(static fn (array $row): string => strip_tags(explode('<div', $row[0])[0]), $view['aaData'] ?? []);
    $page['total'] = (int) ($view['iTotalDisplayRecords'] ?? 0);

    return $page;
};

harness_section('no search');
$all = $list([]);
check('the site has more than one page of templates', $all['total'] > 10);
pin('five rows on page one', 5, count($all['names']));
pin('an empty q is the same list', [$all['total'], $all['names']], (static fn (array $p): array => [$p['total'], $p['names']])($list(['q' => '   '])));

harness_section('what q matches');
pin('a word of the name, any case', ['Password reset'], $list(['q' => 'PASSWORD RESET'])['names']);
pin('the internal name', ['Question about a listing'], $list(['q' => 'email_item_inquiry'])['names']);
$byWord = $list(['q' => 'listing title']);
check('a placeholder as the list shows it', $byWord['total'] > 0 && $byWord['total'] < $all['total']);
$last = end($all['names']) !== false ? $list(['iPage' => (string) (int) ceil($all['total'] / 5)])['names'] : [];
$far  = (string) end($last);
pin('a template from the last page is found on page one', [$far], array_slice($list(['q' => $far])['names'], 0, 1));

harness_section('the page');
$found = $list(['q' => 'Password reset']);
check('the search box keeps the words', str_contains($found['html'], 'name="q"') && str_contains($found['html'], 'value="Password reset"'));
$many = $list(['q' => 'e']);
check('page links keep q', $many['total'] > 5 && str_contains($many['html'], 'q=e'));
$none = $list(['q' => 'zzz-no-such-template']);
pin('no match: no rows and its own empty state', [0, true], [count($none['names']), str_contains($none['html'], 'No email templates match your search.')]);
check('page 3 of a short result goes back', $list(['q' => 'Password reset', 'iPage' => '3'])['redirect'] !== '');

harness_section('odd input');
pin('q as an array is ignored', $all['total'], $list(['q' => ['a' => 'b']])['total']);
pin('a very long q is cut, not an error', 0, count($list(['q' => str_repeat('x', 500)])['names']));

exit(harness_result());

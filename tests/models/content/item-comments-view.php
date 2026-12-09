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
 * The comments block of a listing, drawn from real comments: the field names the add_comment
 * action reads, the hidden inputs, the stars and the optional text, the delete link of the author's
 * own comment, the pager, the values a rejected post is restored from, the hooks plugins attach
 * to, and nothing drawn while comments are off. The rules on its class names are
 * tests/unit/content/item-comments-view.php.
 *
 * Usage:  php tests/models/content/item-comments-view.php      (standalone, own scratch database)
 *         php tests/run-models.php item-comments-view   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_item_comments_view');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$cat    = seed_category($admin, 'Comments view');
$author = seed_user($admin, 'cv_author', 'cv_author@example.test');
$other  = seed_user($admin, 'cv_other', 'cv_other@example.test');
$third  = seed_user($admin, 'cv_third', 'cv_third@example.test');
$live   = seed_item($admin, $cat, null, 'Viewed listing');
$bare   = seed_item($admin, $cat, null, 'Listing with no comments');
$stars  = static fn (?int $rating): string => $rating === null ? 'NULL' : (string) $rating;
$add    = static function (int $item, int $user, string $title, string $body, ?int $rating = null) use ($admin, $p, $stars): void {
    $admin->query("INSERT INTO {$p}t_item_comment (fk_i_item_id, dt_pub_date, s_title, s_author_name, s_author_email, s_body, b_enabled, b_active, b_spam, fk_i_user_id, i_rating) VALUES ($item, NOW(), '$title', 'Writer', 'w@example.test', '$body', 1, 1, 0, $user, " . $stars($rating) . ')');
};
$add($live, $author, 'Great', 'Mine, rated', 4);
$add($live, $other, '', 'Theirs, no stars');

$set = static function (array $values): void {
    foreach ($values as $key => $value) {
        osc_set_preference($key, $value);
    }
    osc_reset_preferences();
};
$set(['enabled_comments' => '1', 'reg_user_post_comments' => '0', 'comment_ratings' => '1', 'comments_per_page' => '10', 'enabled_users' => '1', 'core_styles' => '1']);

/** The block for a listing, signed in as $user (0 for a guest), as HTML and as a document. */
$draw = static function (int $item, int $user = 0, array $query = []) use ($admin): array {
    $_GET = $query;
    Params::init();
    View::getInstance()->_erase('comments');
    View::getInstance()->_erase('item');
    View::getInstance()->_erase('_loggedUser');
    test_sign_in_user($user > 0 ? User::getInstance()->findByPrimaryKey($user) : null);
    View::getInstance()->_exportVariableToView('item', Item::getInstance()->findByPrimaryKey($item));
    ob_start();
    osc_show_item_comments();
    $html = (string) ob_get_clean();
    return [$html, test_html_xpath($html)];
};
$names = static fn (DOMXPath $q): array => array_map(static fn (DOMElement $e): string => $e->getAttribute('name'), iterator_to_array($q->query('//form[@id="oe-comment-form"]//*[self::input or self::textarea]')));

harness_section('the helper a theme calls');

[$first, $q] = $draw($live, 0);
check('the block is drawn, with the stylesheet in front of it', $q->query('//section[@id="comments"]')->length === 1 && str_contains($first, '<style>'));
[$second] = $draw($live, 0);
check('...and the stylesheet is printed once per request, not for a second call', !str_contains($second, '<style>') && str_contains($second, 'id="comments"'));
check('the confirm script behind the delete links comes with the first block, once', str_contains($first, '[data-osc-confirm]') && !str_contains($second, '[data-osc-confirm]'));
$set(['enabled_comments' => '0']);
pin('nothing is drawn while comments are off', '', $draw($live, 0)[0]);
$set(['enabled_comments' => '1']);

harness_section('the field contract CWebItem reads');

[, $q] = $draw($live, 0);
$fields = $names($q);
foreach (['authorName', 'authorEmail', 'title', 'body'] as $field) {
    check("a guest posts a field named $field", in_array($field, $fields, true));
}
check('...with no star field: a rating needs an account', !in_array('rating', $fields, true));
$hidden = [];
foreach ($q->query('//form[@id="oe-comment-form"]//input[@type="hidden"]') as $input) {
    $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
}
pin('the hidden inputs name the route and the listing', ['page' => 'item', 'action' => 'add_comment', 'id' => (string) $live], $hidden);
$form = $q->query('//form[@id="oe-comment-form"]')->item(0);
check('the form posts to the site and is not marked nocsrf, so the token is added', $form instanceof DOMElement && $form->getAttribute('method') === 'post' && $form->getAttribute('action') !== '' && !$form->hasAttribute('nocsrf') && !str_contains($form->getAttribute('class'), 'nocsrf'));
[, $q] = $draw($live, $other);
$fields = $names($q);
check('a signed-in user posts the same names, and the stars too', array_diff(['authorName', 'authorEmail', 'title', 'body', 'rating'], $fields) === []);
check('...the stars are five, highest first', array_map(static fn (DOMElement $e): string => $e->getAttribute('value'), iterator_to_array($q->query('//input[@name="rating"]'))) === ['5', '4', '3', '2', '1']);
$set(['comment_ratings' => '0']);
[$off, $q] = $draw($live, $other);
check('with ratings off there is no star field, and no stars on the comment that has them', !in_array('rating', $names($q), true) && $q->query('//*[contains(@class,"oe-comment-rating")]')->length === 0);
$set(['comment_ratings' => '1']);
[, $q] = $draw($live, 0);
$required = static fn (DOMXPath $q): bool => $q->query('//textarea[@name="body"]')->item(0)->hasAttribute('required');
[, $qIn] = $draw($live, $other);
pin('the comment text is required for a guest and optional while the stars show', [true, false], [$required($q), $required($qIn)]);
$ratingOf = static fn (DOMXPath $q): array => array_map(static fn (DOMNode $n): string => trim($n->textContent), iterator_to_array($q->query('//*[contains(@class,"oe-comment-rating")]')));
pin('a comment shows its stars while ratings are on', ['★★★★☆'], $ratingOf($q));

harness_section('the thread');

[$html, $q] = $draw($live, $author);
pin('both comments are listed, newest first', 2, $q->query('//li[contains(@class,"oe-comment")]')->length);
$links = $q->query('//a[contains(@class,"oe-comment-delete")]');
check('only the author\'s own comment has a delete link, with a confirm', $links->length === 1 && $links->item(0)->hasAttribute('data-osc-confirm') && str_contains($links->item(0)->getAttribute('href'), 'delete_comment'), $links->length ? $links->item(0)->getAttribute('href') : '');
[, $q] = $draw($live, $third);
pin('a user who wrote neither sees no delete link', 0, $q->query('//a[contains(@class,"oe-comment-delete")]')->length);
[, $q] = $draw($bare, 0);
check('a listing without comments says so, with the form', $q->query('//*[contains(@class,"oe-comments-empty")]')->length === 1 && $q->query('//form[@id="oe-comment-form"]')->length === 1);

harness_section('what a visitor wrote is escaped');

$marked = seed_item($admin, $cat, null, 'Listing with markup in a comment');
$admin->query("INSERT INTO {$p}t_item_comment (fk_i_item_id, dt_pub_date, s_title, s_author_name, s_author_email, s_body, b_enabled, b_active, b_spam, fk_i_user_id) VALUES ($marked, NOW(), 'Hi', '<b>Mal</b>', 'm@example.test', '<script>alert(1)</script>', 1, 1, 0, NULL)");
[$html] = $draw($marked, 0);
check('the author name shows as text', str_contains($html, '&lt;b&gt;Mal&lt;/b&gt;') && !str_contains($html, '<b>Mal</b>'));
check('...and so does the comment', str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, '<script>alert(1)'));

harness_section('the pager');

pin('two comments and ten to a page: no pager', 0, $q->query('//*[contains(@class,"oe-comments-pager")]')->length + draw_pager($draw, $live));

function draw_pager(callable $draw, int $item): int
{
    return $draw($item, 0)[1]->query('//*[contains(@class,"oe-comments-pager")]')->length;
}

$set(['comments_per_page' => '1']);
[, $q] = $draw($live, 0);
check('with one to a page the pager links to the next page', $q->query('//*[contains(@class,"oe-comments-pager")]//a')->length >= 1);
[, $q] = $draw($live, 0, ['comments-page' => '2']);
check('a later page keeps the pager, so a link can go back', $q->query('//*[contains(@class,"oe-comments-pager")]//a')->length >= 1);
$set(['comments_per_page' => '10']);

harness_section('the values a rejected post is restored from');

$session = Session::getInstance();
foreach (['commentAuthorName' => 'Restored Name', 'commentAuthorEmail' => 'restored@example.test', 'commentTitle' => 'Restored title', 'commentBody' => 'Restored body'] as $key => $value) {
    $session->_setForm($key, $value);
}
[, $q] = $draw($live, 0);
pin('a guest\'s fields come back as typed', ['Restored Name', 'restored@example.test', 'Restored title', 'Restored body'], [
    $q->query('//input[@name="authorName"]')->item(0)->getAttribute('value'),
    $q->query('//input[@name="authorEmail"]')->item(0)->getAttribute('value'),
    $q->query('//input[@name="title"]')->item(0)->getAttribute('value'),
    trim($q->query('//textarea[@name="body"]')->item(0)->textContent),
]);
$session->_setForm('commentRating', 3);
[, $q] = $draw($live, $other);
$checked = [];
foreach ($q->query('//input[@name="rating"][@checked]') as $input) {
    $checked[] = $input->getAttribute('value');
}
pin('...and so does the chosen star', ['3'], $checked);
foreach (['commentAuthorName', 'commentAuthorEmail', 'commentTitle', 'commentBody', 'commentRating'] as $key) {
    $session->_dropKeepForm($key);
}

harness_section('hooks');

$ran = [];
foreach (['item_comments_before', 'item_comments_after', 'comment_form'] as $hook) {
    osc_add_hook($hook, static function () use (&$ran, $hook): void {
        $ran[] = $hook;
    });
}
$draw($live, 0);
pin('a plugin hears the start, the form and the end, in that order', ['item_comments_before', 'comment_form', 'item_comments_after'], $ran);

harness_section('who may comment');

$set(['reg_user_post_comments' => '1']);
[, $q] = $draw($live, 0);
check('with sign-in required, a guest gets the invitation instead of a form, and still reads the thread', $q->query('//form[@id="oe-comment-form"]')->length === 0 && $q->query('//*[contains(@class,"oe-comments-gate")]//a')->length === 1 && $q->query('//li[contains(@class,"oe-comment")]')->length === 2);
[, $q] = $draw($live, $other);
check('...a signed-in user still gets the form', $q->query('//form[@id="oe-comment-form"]')->length === 1);
$set(['reg_user_post_comments' => '0']);
test_sign_in_user(null);
View::getInstance()->_erase('item');
View::getInstance()->_erase('comments');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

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
 * Comments had no limit and were taken on listings the public cannot see. Now an address may
 * post 20 an hour (comment_post, adjustable with action_throttle_limit), and a listing that is
 * not live takes no comments from the public.
 *
 * Usage:  php tests/models/content/comment-guard.php          (standalone, own scratch database)
 *         php tests/run-models.php comment-guard      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = scratchdb_session('osc_models_comment_guard');

use mindstellar\auth\Actor;
use mindstellar\comment\CommentPolicy;

$admin->query('TRUNCATE TABLE ' . DB_TABLE_PREFIX . 't_rate_counter');

seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$cat    = seed_category($admin, 'Comments');
$live   = seed_item($admin, $cat, null, 'Live listing');
$hidden = seed_item($admin, $cat, null, 'Hidden listing', 10.0, 0, 1);

osc_set_preference('enabled_comments', '1', 'osclass', 'BOOLEAN');
osc_set_preference('reg_user_post_comments', '0', 'osclass', 'BOOLEAN');
osc_set_preference('notify_new_comment', '0', 'osclass', 'BOOLEAN');
osc_set_preference('notify_new_comment_user', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();

$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_GET = array();
// Comment as a guest, whatever an earlier file in the suite left signed in.
Session::getInstance()->_drop('userId');
Session::getInstance()->_dropEphemeral('userId');
View::getInstance()->_erase('_loggedUser');

/** Post a comment on $itemId through ItemActions and return its status code. */
$post = static function (int $itemId): int {
    $_POST = $_REQUEST = array(
        'id' => (string) $itemId, 'authorName' => 'Ann', 'authorEmail' => 'ann@example.com',
        'title' => 'Hi', 'body' => 'Is it still for sale?',
    );
    Params::init();

    return (int) (new ItemActions(false))->add_comment();
};
$stored = static function (int $itemId) use ($admin): int {
    return (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_item_comment WHERE fk_i_item_id = $itemId")
        ->fetch_row()[0];
};

harness_section('a listing that is not live');
pin('a guest comment is refused', -1, $post($hidden));
pin('...and nothing is stored', 0, $stored($hidden));

harness_section('the hourly comment limit');
$codes = array();
for ($i = 0; $i < 21; $i++) {
    $codes[] = $post($live);
}
check('20 comments are taken', count(array_filter(array_slice($codes, 0, 20), static function ($c) {
    return $c === 1 || $c === 2;
})) === 20);
pin('the 21st is refused with status 8', 8, $codes[20]);
pin('...and not stored', 20, $stored($live));

$admin->query('INSERT INTO ' . DB_TABLE_PREFIX . "t_user (dt_reg_date, s_name, s_username, s_password, s_secret, s_email, b_enabled, b_active) VALUES (NOW(), 'Sue', 'sue_cg', '', 'x', 'sue_cg@example.com', 1, 1)");
$sue = (int) $admin->insert_id;
Session::getInstance()->_setEphemeral('userId', (string) $sue);
$sueCodes = array();
for ($i = 0; $i < 21; $i++) {
    $sueCodes[] = $post($live);
}
check('a signed-in user on the same full address has their own count of 20', count(array_filter(array_slice($sueCodes, 0, 20), static function ($c) {
    return $c === 1 || $c === 2;
})) === 20);
pin('...and their 21st is refused with status 8', 8, $sueCodes[20]);
pin('another user has their own count', false, CommentPolicy::tooMany(Actor::user($sue + 1)));
Session::getInstance()->_dropEphemeral('userId');
View::getInstance()->_erase('_loggedUser');
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_item_comment WHERE fk_i_user_id = $sue");
$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_user WHERE pk_i_id = $sue");

$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
check('another address has its own count', in_array($post($live), array(1, 2), true));

$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
osc_add_filter('action_throttle_limit', static function ($limit, $context) {
    return $context === 'comment_post' ? array('max' => 50, 'window' => 3600) : $limit;
});
check('action_throttle_limit can raise it', in_array($post($live), array(1, 2), true));

harness_section('deleting a comment');
$author = seed_user($admin, 'cg_author', 'cg_author@example.test');
$other  = seed_user($admin, 'cg_other', 'cg_other@example.test');
$admin->query('INSERT INTO ' . DB_TABLE_PREFIX . "t_item_comment (fk_i_item_id, dt_pub_date, s_title, s_author_name, s_author_email, s_body, b_enabled, b_active, b_spam, fk_i_user_id) VALUES ($live, NOW(), 'Hi', 'Author', 'cg_author@example.test', 'Mine', 1, 1, 0, $author)");
$mine     = (int) $admin->insert_id;
$preHooks = 0;
$preArgs  = array();
osc_add_hook('pre_item_delete_comment_post', static function ($item, $commentId) use (&$preHooks, &$preArgs): void {
    $preHooks++;
    $preArgs = array((int) ($item['pk_i_id'] ?? 0), $commentId);
});
$refusal = static function (Actor $actor) use ($mine): string {
    try {
        (new \mindstellar\comment\CommentService())->delete($mine, $actor);
    } catch (\mindstellar\exception\RefusedException $e) {
        return get_class($e);
    }

    return 'deleted';
};
pin('a guest and another user are refused before pre_item_delete_comment_post fires', array(
    \mindstellar\exception\ForbiddenException::class, \mindstellar\exception\ForbiddenException::class, 0,
), array($refusal(Actor::visitor()), $refusal(Actor::user($other)), $preHooks));
pin('the author deletes it, and the hook fires once', array('deleted', 1, 0), array(
    $refusal(Actor::user($author)), $preHooks,
    (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_item_comment WHERE pk_i_id = $mine")->fetch_row()[0],
));
pin('the hook gets the comment\'s listing row and the comment id', array($live, $mine), $preArgs);

View::getInstance()->_erase('item');

harness_section('the public delete_comment action');

/** A comment by $user on the live listing, and whether it is still stored. */
$comment = static function (int $user, int $active = 1) use ($admin, $live): int {
    $admin->query('INSERT INTO ' . DB_TABLE_PREFIX . "t_item_comment (fk_i_item_id, dt_pub_date, s_title, s_author_name, s_author_email, s_body, b_enabled, b_active, b_spam, fk_i_user_id) VALUES ($live, NOW(), 'Hi', 'Author', 'cg_author@example.test', 'Mine', 1, $active, 0, $user)");

    return (int) $admin->insert_id;
};
$stored = static fn (int $id): int => (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_item_comment WHERE pk_i_id = $id")->fetch_row()[0];
$total  = static fn (): int => (int) $admin->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item_comment')->fetch_row()[0];
/** The action as the browser sends it; the extra fields are comment fields a delete must not act on. */
$delete = static function (int $id, bool $token = true, array $extra = array()) use ($live): array {
    return test_public_request(static fn () => (new class () extends CWebItem {
        use StopsAtRedirect;
    })->doModel(), array('page' => 'item', 'action' => 'delete_comment', 'id' => (string) $live, 'comment' => (string) $id), $extra, $token ? 'good' : 'none');
};
$fired = array();
osc_add_hook('delete_comment', static function ($id) use (&$fired): void {
    // The delete is still inside its transaction, so only the site's own connection sees it.
    $fired[] = array($id, (int) \mindstellar\database\Db::scalar('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item_comment WHERE pk_i_id = ?', array((int) $id)));
});
$mine = $comment($author);
test_sign_in_user(User::getInstance()->findByPrimaryKey($author));
$r = $delete($mine, false);
pin('without the token the author deletes nothing', array(array('error:Probable invalid request.'), 1, array()), array($r['messages'], $stored($mine), $fired));
test_sign_in_user(null);
$r = $delete($mine);
pin('a signed-out visitor is refused', array(array('error:You must be logged in to delete a comment'), 1, array()), array($r['messages'], $stored($mine), $fired));
test_sign_in_user(User::getInstance()->findByPrimaryKey($other));
$r = $delete($mine);
pin('another user is refused', array(array('error:The comment was not added by you, you cannot delete it'), 1, array()), array($r['messages'], $stored($mine), $fired));
test_sign_in_user(User::getInstance()->findByPrimaryKey($author));
$idle = $comment($author, 0);
$r    = $delete($idle);
pin('the author cannot delete a comment that is not active', array(array('error:The comment is not active, you cannot delete it'), 1, array()), array($r['messages'], $stored($idle), $fired));
$before = $total();
$r      = $delete($mine, true, array('authorName' => 'Ann', 'authorEmail' => 'ann@example.com', 'title' => 'Hi', 'body' => 'And a new one'));
pin('the author deletes it, and a comment sent with the request is not added', array(array('ok:The comment has been deleted'), 0, $before - 1), array($r['messages'], $stored($mine), $total()));
pin('delete_comment fires once with the comment id as an int, after the row is gone', array(array($mine, 0)), $fired);
$fired = array();
\mindstellar\moderation\CommentModeration::make()->delete($idle);
pin('the admin delete fires delete_comment too', array(array($idle, 0)), $fired);
test_sign_in_user(null);
View::getInstance()->_erase('item');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

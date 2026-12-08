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
 * A request that would end in a redirect, a 404 or the login page throws TestRedirect instead,
 * so a test can drive real controllers. Load it after boot.php, before anybody signs in.
 *
 *     $page = new class () extends CAdminUsers {
 *         use StopsAtRedirect;
 *     };
 *
 * A DB-free test of an admin screen first calls
 * osc_remove_hook('init_admin', '_osc_admin_toolbar_init'): the toolbar counts comments.
 */

/** Where the request was sent; the code is the HTTP status, 0 when the product named none. */
final class TestRedirect extends RuntimeException
{
    public function __construct(public readonly string $url, int $status = 0)
    {
        parent::__construct('Redirect to ' . $url, $status);
    }
}

/**
 * Every redirect saves the flash messages first, so this is where one stops: also the one of a
 * refused CSRF token, which no controller method sees.
 */
final class TestSession extends Session
{
    public function _flushFlashMessages()
    {
        $caller = debug_backtrace(0, 2)[1] ?? [];
        if (($caller['class'] ?? '') === \mindstellar\utility\Utils::class && $caller['function'] === 'redirectTo') {
            throw new TestRedirect((string) $caller['args'][0], (int) ($caller['args'][1] ?? 0));
        }
        parent::_flushFlashMessages();
    }
}

/** For a controller: its login page and its 404 throw too, where the real ones exit. */
trait StopsAtRedirect
{
    public function showAuthFailPage()
    {
        throw new TestRedirect(OC_ADMIN ? osc_admin_base_url(true) . '?page=login' : osc_user_login_url());
    }

    public function do404()
    {
        throw new TestRedirect('404', 404);
    }
}

/**
 * Run one request and return what came of it.
 *
 * @param callable $run      makes the controller and runs it
 * @param string   $messages 'admin', or 'pubMessages' for the public site
 *
 * @return array{html:string, redirect:string, messages:list<string>} the messages as "error:text"
 */
function test_request(callable $run, string $messages = 'admin'): array
{
    Session::getInstance()->_dropMessage($messages);
    $redirect = '';
    ob_start();
    try {
        $run();
    } catch (TestRedirect $e) {
        $redirect = $e->url;
    } finally {
        $html = (string) ob_get_clean();
    }

    return [
        'html'     => $html,
        'redirect' => $redirect,
        'messages' => array_map(
            static fn (array $m): string => $m['type'] . ':' . $m['msg'],
            Session::getInstance()->_getMessage($messages) ?: []
        ),
    ];
}

/**
 * Send one request to an admin screen, with the CSRF token unless $token is false.
 *
 * @param callable            $run   makes the controller and runs it
 * @param array<string,mixed> $post
 * @param array<string,mixed> $query more of the address
 *
 * @return array{html:string, redirect:string, messages:list<string>, status:int}
 */
function test_admin_request(callable $run, string $page, string $action, array $post = [], array $query = [], bool $token = true): array
{
    $_GET     = $query + ['page' => $page, 'action' => $action];
    $_POST    = $post + ($token ? test_csrf_fields() : []);
    $_REQUEST = $_POST + $_GET;
    Params::init();
    http_response_code(200);

    return test_request($run) + ['status' => (int) http_response_code()];
}

test_instance(Session::class, new TestSession());
// A controller sends a request for another host to the site's own.
$_SERVER['HTTP_HOST'] ??= (string) preg_replace('~^https?://([^/]+).*$~', '$1', WEB_PATH);
Params::init();

/* file end: ./tests/lib/stops-at-redirect.php */

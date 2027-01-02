<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Class Session
 */
class Session
{
    use \mindstellar\base\SharedInstance;

    /** Bytes of cookie value the flash messages may take; the name and attributes need the rest of 4096. */
    public const FLASH_BUDGET = 3800;

    //attributes
    private $session = array();
    private $ephemeral = array();
    private $messages = array();
    private $form = array();
    private $keepForm = array();
    private $started = false;
    /** @var array<string,true> keys forgotten for this request; never read back from $_SESSION */
    private $forgotten = array();

    /**
     * Seed the in-memory default containers so reads are safe before (or without) a
     * physical session. This touches only the in-memory copy — it never starts a session
     * or writes $_SESSION, so anonymous read-only requests stay cookieless and cacheable.
     */
    public function __construct()
    {
        $this->seedDefaults();
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Physically start (or resume) a session immediately. This is the explicit, eager
     * entry point: any caller is guaranteed a live $_SESSION afterwards. Kept eager so the
     * historical contract holds for third-party themes/plugins (and core logout/install)
     * that call it and then touch $_SESSION directly.
     *
     * @return void
     */
    public function session_start()
    {
        $this->ensureStarted();
    }

    /**
     * Lazily attach to a session: resume it only if the visitor already carries the cookie,
     * otherwise stay deferred so anonymous read-only requests send no Set-Cookie and no
     * no-cache headers and stay cacheable. The first write (see _set) starts one on demand.
     * The bootstrap uses this so merely loading a page never forces a session.
     *
     * @return void
     */
    public function session_resume()
    {
        $this->maybeResume();
        $this->seedDefaults();
    }

    /**
     * Resume the session only when a session cookie is already present.
     *
     * @return void
     */
    private function maybeResume()
    {
        if (!$this->started && isset($_COOKIE['osclass'])) {
            $this->ensureStarted();
        }
    }

    /**
     * Physically start (or resume) the PHP session and mark it active. Idempotent.
     *
     * @return void
     */
    private function ensureStarted()
    {
        if ($this->started) {
            return;
        }
        $this->started = true;

        // Values written in-memory before the physical start (e.g. default containers).
        $pending = $this->session;
        $this->configureCookieParams();

        if (!isset($_SESSION)) {
            session_name('osclass');
            if (!$this->_session_start()) {
                session_id(session_create_id());
                session_start();
                session_regenerate_id();
            }
        }

        // Persisted state wins; re-apply anything written before the session started.
        foreach ($pending as $key => $value) {
            if (!array_key_exists($key, $_SESSION)) {
                $_SESSION[$key] = $value;
            }
        }
        $this->session = array_diff_key($_SESSION, $this->forgotten);
        $this->seedDefaults();
    }

    /**
     * Apply Shopclass cookie params (domain, secure under HTTPS) plus SameSite=Lax hardening.
     *
     * @return void
     */
    private function configureCookieParams()
    {
        $params = session_get_cookie_params();
        if (defined('COOKIE_DOMAIN')) {
            $params['domain'] = COOKIE_DOMAIN;
        }
        if (isset($_SERVER['HTTPS'])) {
            $params['secure'] = true;
        }
        session_set_cookie_params(array(
            'lifetime' => $params['lifetime'],
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }

    /**
     * Seed the in-memory default containers (messages/keepForm/form) without starting a
     * session or writing $_SESSION.
     *
     * @return void
     */
    private function seedDefaults()
    {
        foreach (array('keepForm', 'form') as $key) {
            if (!isset($this->session[$key])) {
                $this->session[$key] = array();
            }
        }
    }

    /**
     * Start the session, refusing a malformed session id supplied by the client.
     *
     * @return bool
     */
    public function _session_start()
    {
        $sn = session_name();
        if (isset($_COOKIE[$sn])) {
            $sessid = $_COOKIE[$sn];
        } elseif (isset($_GET[$sn])) {
            $sessid = $_GET[$sn];
        } else {
            return session_start();
        }

        if (!preg_match('/^[a-zA-Z0-9,\-]{22,256}$/', $sessid)) {
            return false;
        }

        return session_start();
    }

    /**
     * One session value, falling back to the request-scoped ephemeral store.
     *
     * @param string $key
     *
     * @return mixed '' when the key is set in neither store
     */
    public function _get($key)
    {
        $this->maybeResume();

        // A physical session value wins; otherwise fall back to a request-scoped
        // ephemeral value (see _setEphemeral) so cookie-authenticated identity is
        // readable through the same API without a session having been started.
        return $this->session[$key] ?? $this->ephemeral[$key] ?? '';
    }

    /**
     * Whether a key is set in the session or the ephemeral store.
     *
     * @param string $key
     *
     * @return bool
     * @since 4.0.0
     */
    public function _has($key)
    {
        $this->maybeResume();

        return isset($this->session[$key]) || isset($this->ephemeral[$key]);
    }
    /**
     * Write a session value, starting a physical session if one is not running.
     *
     * @param string $key
     * @param mixed  $value
     *
     * @return void
     */
    public function _set($key, $value)
    {
        $this->ensureStarted();
        $_SESSION[$key]      = $value;
        $this->session[$key] = $value;
    }

    /**
     * Set a request-scoped value that is readable via _get()/_has() but never persisted.
     *
     * Unlike _set(), this touches neither $_SESSION nor starts a physical session, and it
     * is deliberately excluded from the pending-write merge in ensureStarted(). It exists so
     * identity resolved from a signed cookie can be exposed through the historical
     * Session::_get('userId') API while the visitor stays session-free and cacheable.
     *
     * @param string $key
     * @param mixed  $value
     *
     * @return void
     */
    public function _setEphemeral($key, $value)
    {
        $this->ephemeral[$key] = $value;
    }

    /**
     * Drop a request-scoped ephemeral value (e.g. on logout).
     *
     * @param string $key
     *
     * @return void
     */
    public function _dropEphemeral($key)
    {
        unset($this->ephemeral[$key]);
    }

    /**
     * Forget keys for the rest of this request only; the stored session keeps them. A running
     * session is closed unwritten first, so nothing later in the request can save a change.
     *
     * @param string[] $keys
     *
     * @return void
     */
    public function _forgetForRequest(array $keys)
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        foreach ($keys as $key) {
            $this->forgotten[$key] = true;
            unset($this->session[$key], $this->ephemeral[$key]);
            if (isset($_SESSION)) {
                unset($_SESSION[$key]);
            }
        }
    }

    /**
     * Destroy the physical session, if one is running, and mark this instance detached.
     *
     * @return void
     */
    public function session_destroy()
    {
        // Sessions are lazy now, so this can be reached with none started — e.g. the secure
        // base controllers call logout() (which lands here) for any not-logged-in visitor.
        // Destroying an uninitialised session raises a PHP warning, so guard on the status.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->started = false;
    }

    /**
     * Destroy the session and tell the browser to drop its session cookie, so a copy of the
     * old id is worth nothing. Used on sign-out. A value set afterwards starts a new session.
     *
     * @return void
     */
    public function session_end()
    {
        // Resume a session the browser names, so its stored data is removed and not orphaned.
        $this->maybeResume();
        $this->session_destroy();
        if (isset($_COOKIE['osclass'])) {
            if (!headers_sent()) {
                $this->configureCookieParams();
                $params = session_get_cookie_params();
                // Not Cookie::write(): the clear must match PHP's own session cookie path, domain and secure flag.
                setcookie('osclass', '', array(
                    'expires'  => time() - 3600,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => $params['secure'],
                    'httponly' => true,
                    'samesite' => 'Lax',
                ));
            }
            unset($_COOKIE['osclass']);
        }
        // Unset, not emptied: a later write then starts a new session under a new id.
        unset($_SESSION);
        $this->session = array();
        $this->seedDefaults();
    }

    /**
     * Drop a session value.
     *
     * @param string $key
     *
     * @return void
     */
    public function _drop($key)
    {
        unset($_SESSION[$key], $this->session[$key]);
    }

    /**
     * Remember where the visitor came from, so a form can send them back afterwards.
     *
     * @param string $value
     *
     * @return void
     */
    public function _setReferer($value)
    {
        $this->ensureStarted();
        $_SESSION['osc_http_referer']            = $value;
        $this->session['osc_http_referer']       = $value;
        $_SESSION['osc_http_referer_state']      = 0;
        $this->session['osc_http_referer_state'] = 0;
    }

    /**
     * The remembered referer, or '' when none was stored.
     *
     * @return string
     */
    public function _getReferer()
    {
        return $this->session['osc_http_referer'] ?? '';
    }

    /**
     * Dump the session values, for debugging.
     *
     * @return void
     */
    public function _view()
    {
        print_r($this->session);
    }

    /**
     * Queue a flash message under a bucket, carried to the next request by cookie.
     *
     * @param string $key   Bucket, e.g. 'admin' or 'pubMessages'
     * @param string $value
     * @param string $type  'error' | 'ok' | …
     * @param bool   $dismissible false for a message that shows no dismiss button
     * @param string $topic       what the message is about, e.g. 'listing:12'; the page the visitor
     *                            lands on can then skip a second message about the same thing
     *
     * @return void
     */
    public function _setMessage($key, $value, $type, bool $dismissible = true, string $topic = '')
    {
        // Flash messages live in a request-scoped store (see below), never $_SESSION, so
        // adding one does not start a session. They are carried across the following
        // redirect in a short-lived, HMAC-signed cookie by _flushFlashMessages().
        $message = array('msg' => str_replace(PHP_EOL, '<br />', $value), 'type' => $type);
        if (!$dismissible) {
            $message['dismissible'] = false;
        }
        if ($topic !== '') {
            $message['topic'] = $topic;
        }
        $this->messages[$key][] = $message;
    }

    /**
     * Whether a message about $topic is already queued in a bucket.
     */
    public function _hasTopic(string $key, string $topic): bool
    {
        $queued = $this->messages[$key] ?? array();

        return is_array($queued) && in_array($topic, array_column($queued, 'topic'), true);
    }

    /**
     * The queued flash messages in a bucket.
     *
     * @param string $key
     *
     * @return array<int,array{msg:string,type:string}>|string '' when the bucket is empty
     */
    public function _getMessage($key)
    {
        return $this->messages[$key] ?? '';
    }

    /**
     * Discard a bucket of flash messages.
     *
     * @param string $key
     *
     * @return void
     */
    public function _dropMessage($key)
    {
        unset($this->messages[$key]);
    }

    /**
     * Load flash messages left by the previous request from the signed cookie into the
     * request-scoped store, then clear the cookie (single-use). Call once, early in the
     * bootstrap — before any output — so clearing the cookie can still emit a header and a
     * mere GET that only *reads* flash messages never starts a session.
     *
     * @return void
     */
    public function _loadFlashMessages()
    {
        $value = $_COOKIE['oc_flash'] ?? '';
        if ($value === '') {
            return;
        }
        \Cookie::write('oc_flash', '', time() - 3600);
        unset($_COOKIE['oc_flash']);

        $messages = $this->decodeSignedStore('oc_flash', $value);
        if (!empty($messages)) {
            $this->messages = $messages;
        }
    }

    /**
     * Persist any pending flash messages into the signed cookie so the next request can show
     * them. Called right before a redirect (the moment a flash needs to survive), while
     * headers can still be sent. Messages already rendered — and dropped — this request are
     * simply not present, so they are not carried over.
     *
     * @return void
     */
    public function _flushFlashMessages()
    {
        if (empty($this->messages)) {
            return;
        }
        $messages = self::fitFlashMessages($this->messages);
        \Cookie::write('oc_flash', $this->encodeSignedStore('oc_flash', $messages, 300), time() + 300);
    }

    /**
     * The flash messages cut down so their signed cookie value stays within $budget bytes, since
     * a browser drops a cookie over 4096 bytes. The first messages are kept in bucket order and
     * one "…and N more" line, of the first dropped message's type, ends the bucket it was in.
     *
     * @param array<string,mixed> $messages bucket => list of ['msg' => string, 'type' => string]
     * @param int                 $budget   bytes of packed cookie value
     *
     * @return array<string,mixed>
     */
    public static function fitFlashMessages(array $messages, int $budget = self::FLASH_BUDGET): array
    {
        if (self::packedLength($messages) <= $budget) {
            return $messages;
        }
        $queue = array();
        foreach ($messages as $bucket => $list) {
            foreach (is_array($list) ? $list : array() as $message) {
                $queue[] = array((string)$bucket, $message);
            }
        }
        $total = count($queue);
        $kept  = array();
        $done  = 0;
        foreach ($queue as $i => [$bucket, $message]) {
            $try            = $kept;
            $try[$bucket][] = $message;
            if (self::packedLength(self::withMore($try, $queue, $i + 1)) > $budget) {
                break;
            }
            $kept = $try;
            $done = $i + 1;
        }
        if ($done > 0) {
            return self::withMore($kept, $queue, $done);
        }
        if ($total === 0) {
            return array();
        }

        // Even the first message alone is too long: cut it, as plain text, until it fits.
        [$bucket, $message] = $queue[0];
        $html = is_array($message) ? (string)($message['msg'] ?? '') : '';
        $text = html_entity_decode(\mindstellar\utility\Sanitize::stripTags(str_replace('<br />', ' ', $html)), ENT_QUOTES, 'UTF-8');
        $low  = 0;
        $high = mb_strlen($text);
        $best = array();
        while ($low <= $high) {
            $mid        = intdiv($low + $high, 2);
            $cut        = is_array($message) ? $message : array();
            $cut['msg'] = self::cutText($text, $mid);
            $try        = self::withMore(array($bucket => array($cut)), $queue, 1);
            if (self::packedLength($try) <= $budget) {
                $best = $try;
                $low  = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $best;
    }

    /**
     * $kept plus, when the messages from $next on are left out, the "…and N more" line in the
     * bucket and type of the first one left out.
     *
     * @param array<string,mixed>              $kept
     * @param array<int,array{0:string,1:mixed}> $queue
     *
     * @return array<string,mixed>
     */
    private static function withMore(array $kept, array $queue, int $next): array
    {
        $left = count($queue) - $next;
        if ($left <= 0) {
            return $kept;
        }
        [$bucket, $message] = $queue[$next];
        $line = function_exists('__') ? __('…and %d more') : '…and %d more';
        $more = array(
            'msg'  => sprintf($line, $left),
            'type' => is_array($message) ? ($message['type'] ?? '') : '',
        );
        foreach (array_slice($queue, $next) as [, $hidden]) {
            if (is_array($hidden) && !empty($hidden['topic'])) {
                $more['topic'] = $hidden['topic'];
                break;
            }
        }
        $kept[$bucket][] = $more;

        return $kept;
    }

    /** Plain $text cut to $width characters plus "…", escaped for HTML. */
    private static function cutText(string $text, int $width): string
    {
        return \mindstellar\utility\Escape::text(mb_substr($text, 0, $width), ENT_QUOTES, 'UTF-8') . '…';
    }

    /**
     * The length of the value SignedPayload::pack() makes of $data: base64url JSON with the
     * expiry added, a dot and a 43-character signature.
     *
     * @param array<string,mixed> $data
     */
    private static function packedLength(array $data): int
    {
        $data['x'] = time() + 300;

        return (int)ceil(strlen((string)json_encode($data)) * 4 / 3) + 1 + 43;
    }

    /**
     * Sign a value for a standalone cookie store (flash, form repop), bound to the cookie's
     * name, so a visitor cannot forge flash HTML or form input.
     *
     * @param string $name cookie name, which is the signing purpose
     * @param array  $data
     * @param int    $ttl  seconds
     *
     * @return string
     */
    private function encodeSignedStore($name, array $data, $ttl)
    {
        return \mindstellar\security\SignedPayload::pack('cookie-store:' . $name, $data, $ttl);
    }

    /**
     * The data of a signed cookie-store value; empty unless it is genuine and unexpired.
     *
     * @param string $name
     * @param mixed  $value
     *
     * @return array
     */
    private function decodeSignedStore($name, $value)
    {
        if (!is_string($value) || $value === '') {
            return array();
        }

        return \mindstellar\security\SignedPayload::unpack('cookie-store:' . $name, $value) ?? array();
    }

    /**
     * Mark a stashed form value to survive _clearVariables().
     *
     * @param string $key
     *
     * @return void
     */
    public function _keepForm($key)
    {
        $this->keepForm[$key] = 1;
    }

    /**
     * Unmark one kept form value, or all of them when $key is ''.
     *
     * @param string $key
     *
     * @return void
     */
    public function _dropKeepForm($key = '')
    {
        if ($key) {
            unset($this->keepForm[$key]);
        } else {
            $this->keepForm = array();
        }
    }

    /**
     * Stash a submitted form value so a form can be refilled after a validation error. Held in
     * a request-scoped store (never $_SESSION, so it starts no session) and carried across the
     * redirect back to the form in a signed cookie by _flushFormData().
     *
     * @param string $key
     * @param mixed  $value
     *
     * @return void
     */
    public function _setForm($key, $value)
    {
        $this->form[$key] = $value;
    }

    /**
     * One stashed form value, or the whole stash when $key is ''.
     *
     * @param string $key
     *
     * @return mixed '' when the key was not stashed; the whole array when $key is ''
     */
    public function _getForm($key = '')
    {
        if ($key) {
            return $this->form[$key] ?? '';
        }

        return $this->form;
    }

    /**
     * The keys marked to survive _clearVariables().
     *
     * @return array<string,int>
     */
    public function _getKeepForm()
    {
        return $this->keepForm;
    }

    /**
     * Dump the queued flash messages, for debugging.
     *
     * @return void
     */
    public function _viewMessage()
    {
        print_r($this->messages);
    }

    /**
     * Dump the stashed form values, for debugging.
     *
     * @return void
     */
    public function _viewForm()
    {
        print_r($this->form);
    }

    /**
     * Dump the kept-form keys, for debugging.
     *
     * @return void
     */
    public function _viewKeep()
    {
        print_r($this->keepForm);
    }

    /**
     * Drop every stashed form value that is not marked kept.
     *
     * @return void
     */
    public function _clearVariables()
    {
        foreach ($this->form as $key => $value) {
            if (!isset($this->keepForm[$key])) {
                unset($this->form[$key]);
            }
        }
    }

    /**
     * Load form-repopulation data left by the previous request from its signed cookie into the
     * request-scoped store. Called once, early in the bootstrap. When nothing is marked to
     * keep the data is single-use (consume and clear the cookie); when some keys are kept
     * (a multi-step post that detours through, e.g., the login page) the cookie is re-written
     * so it survives an intermediate render-only request that never redirects.
     *
     * @return void
     */
    public function _loadFormData()
    {
        $value = $_COOKIE['oc_form'] ?? '';
        if ($value === '') {
            return;
        }
        $data           = $this->decodeSignedStore('oc_form', $value);
        $this->form     = (isset($data['f']) && is_array($data['f'])) ? $data['f'] : array();
        $this->keepForm = (isset($data['k']) && is_array($data['k'])) ? $data['k'] : array();

        if (!empty($this->keepForm)) {
            $kept = $this->encodeSignedStore('oc_form', array('f' => $this->form, 'k' => $this->keepForm), 1800);
            \Cookie::write('oc_form', $kept, time() + 1800);
        } else {
            \Cookie::write('oc_form', '', time() - 3600);
            unset($_COOKIE['oc_form']);
        }
    }

    /**
     * Persist pending form-repopulation data into the signed cookie so the form can be refilled
     * after the redirect back to it. Called right before a redirect (in Utils::redirectTo). A
     * value too large for a cookie is skipped rather than silently truncated — the form simply
     * will not pre-fill that one time.
     *
     * @return void
     */
    public function _flushFormData()
    {
        if (empty($this->form) && empty($this->keepForm)) {
            if (isset($_COOKIE['oc_form'])) {
                \Cookie::write('oc_form', '', time() - 3600);
            }

            return;
        }
        $value = $this->encodeSignedStore('oc_form', array('f' => $this->form, 'k' => $this->keepForm), 1800);
        if (strlen($value) > 3800) {
            return;
        }
        \Cookie::write('oc_form', $value, time() + 1800);
    }

    /**
     * Forget the remembered referer.
     *
     * @return void
     */
    public function _dropReferer()
    {
        unset(
            $_SESSION['osc_http_referer'],
            $this->session['osc_http_referer'],
            $_SESSION['osc_http_referer_state'],
            $this->session['osc_http_referer_state']
        );
    }
}

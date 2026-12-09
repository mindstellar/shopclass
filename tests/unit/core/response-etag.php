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
 * The validator that lets a repeat request answer 304, and the token bucket it rests on.
 *
 * Public pages are told to revalidate on every use (`max-age=0`) and carried nothing to
 * revalidate against, so every one of those checks returned the whole page.
 *
 * The validator is a plain hash of what was sent, which only works because a render is
 * deterministic. It was not: the CSRF token stamped its issue time to the second, making
 * every render of a page different, and that was the *only* thing that differed. Rounding
 * the stamp onto Csrf::ISSUE_BUCKET is what makes a page stable, and it is also what keeps
 * the validator honest — a page carrying a token turns over once a bucket, so a browser
 * can never revalidate against a body whose token has stopped being accepted.
 *
 * Both halves are pinned here: the hash, and the bucket through Csrf's own behaviour.
 * Which responses get a validator at all — not a personalised one, not a redirect, not a
 * POST — is decided by header state that cannot be stubbed (headers_list() and friends are
 * built-ins) and is verified against a running site instead.
 *
 * Usage:  php tests/unit/core/response-etag.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$page = '<html><body>hello</body></html>';

/** One cacheable GET of $page carrying this If-None-Match: the status and the body sent. */
$serve = static function (string $ifNoneMatch) use ($page): array {
    $_SERVER['REQUEST_METHOD']     = 'GET';
    $_SERVER['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
    Params::init();
    osc_mark_response_cacheable();
    http_response_code(200);
    $body = osc_response_etag($page);

    return array(http_response_code(), $body);
};
// Before any output: once the first line is printed no header can be sent.
$repeat = $serve('"other", W/' . osc_response_etag_value($page));
$fresh  = $serve('"other"');

harness_section('the validator identifies the bytes that were sent');

pin(
    'the same body yields the same validator',
    osc_response_etag_value($page),
    osc_response_etag_value($page)
);
check('it is quoted, as an ETag must be', osc_response_etag_value($page)[0] === '"');
check(
    'a changed body yields a different one',
    osc_response_etag_value($page) !== osc_response_etag_value('<html><body>hello!</body></html>')
);
check('a one-character change is enough', osc_response_etag_value('a') !== osc_response_etag_value('b'));
check(
    'an empty body is not confused with a rendered one',
    osc_response_etag_value('') !== osc_response_etag_value($page)
);

/* Nothing is masked, so anything that does vary between renders yields a different
   validator and simply no 304 — the behaviour there was before any of this, never a
   stale page. */
check(
    'a per-render difference changes the validator rather than being ignored',
    osc_response_etag_value($page) !== osc_response_etag_value($page . '<!-- 12 ms -->')
);

harness_section('If-None-Match is read as a list, weak tags included');

$tag = osc_response_etag_value($page);
check('the exact tag matches', osc_etag_matches($tag, $tag));
check('a tag weakened by gzip or a CDN matches', osc_etag_matches('W/' . $tag, $tag));
check('a tag anywhere in a list matches', osc_etag_matches('"other", W/' . $tag . ' , "third"', $tag));
check('* matches', osc_etag_matches(' * ', $tag));
check('another tag does not', !osc_etag_matches('"other", W/"x"', $tag));
check('an empty header does not', !osc_etag_matches('', $tag));
check('the tag without its quotes does not', !osc_etag_matches(trim($tag, '"'), $tag));
pin('tags come back quoted, W/ removed', array('"a"', '"b"'), osc_etag_tags('"a", W/"b",'));
pin('a page asked for again with its weak tag in a list answers 304 and no body', array(304, ''), $repeat);
pin('...with another tag, 200 and the page', array(200, $page), $fresh);

harness_section('Server-Timing reports the build time without touching the page');

pin('milliseconds with one decimal', 'app;dur=84.2;desc="Page build"', osc_server_timing_value(100.0, 100.0842));
pin('a clock that went backwards reads zero', 'app;dur=0.0;desc="Page build"', osc_server_timing_value(100.0, 99.0));
pin('the body passes through unchanged', '<html><body>hello</body></html>', osc_response_server_timing('<html><body>hello</body></html>'));
check('HTML is HTML', \mindstellar\security\Csrf::isHtmlResponse('<html></html>', array('Content-Type: text/html; charset=UTF-8')));
check('JSON is not', !\mindstellar\security\Csrf::isHtmlResponse('{"a":1}', array('Content-Type: application/json')));
check('undeclared JSON is not', !\mindstellar\security\Csrf::isHtmlResponse('{"a":1}', array()));

harness_section('the token stamp is bucketed, which is what makes a render repeatable');

$ref    = new ReflectionClass('mindstellar\\security\\Csrf');
$bucket = $ref->getConstant('ISSUE_BUCKET');
$life   = $ref->getConstant('TOKEN_LIFETIME');
$skew   = $ref->getConstant('CLOCK_SKEW');
$issued = $ref->getMethod('issuedAt');
if (PHP_VERSION_ID < 80100) {
    $issued->setAccessible(true);
}

check('a bucket is configured', is_int($bucket) && $bucket > 0);
pin('the stamp is a multiple of the bucket', 0, $issued->invoke(null) % $bucket);
check('...and never in the future, so it cannot trip the skew guard', $issued->invoke(null) <= time());
check('...nor further back than one bucket', time() - $issued->invoke(null) < $bucket);

/* Bucketing issues a token up to one bucket "early", so it expires that much sooner. That
   has to stay well short of its own lifetime, or a form rendered late in a bucket would
   arrive close to dead. */
check(
    'a bucketed token keeps most of its life',
    $life - $bucket >= $life / 2,
    sprintf('worst case %ds of %ds', $life - $bucket, $life)
);
check('the bucket is longer than the clock-skew allowance', $bucket > $skew);

/* A body holding a token must not be revalidatable for longer than the token is accepted:
   the body changes when the bucket does, so the bucket bounds it. */
check('a body cannot outlive its token', $bucket <= $life);

exit(harness_result());

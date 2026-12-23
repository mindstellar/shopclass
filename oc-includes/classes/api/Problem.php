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

namespace mindstellar\api;

use mindstellar\exception\BlockedException;
use mindstellar\exception\ConflictException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\exception\RefusedException;
use mindstellar\messaging\MessagePolicy;
use mindstellar\utility\ProjectLinks;

/**
 * RFC 9457 problem answers and the error catalogue. `code` is the stable name a client branches on,
 * `detail` says what went wrong this time, and plugins add `ext_<slug>_<name>` codes on
 * `api_problem_codes`.
 */
final class Problem
{
    /** @api Where the `type` URLs point. */
    public const TYPE_BASE = ProjectLinks::API_ERRORS;

    /** @api A plugin's code: `ext_<slug>_<name>`, the slug's `-` written `_`. */
    public const PLUGIN_CODE = '/^ext_[a-z0-9]+(?:_[a-z0-9]+)+$/D';

    /** ForbiddenException reason => code. */
    private const REFUSALS = [
        ForbiddenException::BANNED    => 'banned',
        ForbiddenException::DISABLED  => 'feature_disabled',
        ForbiddenException::SIGN_IN   => 'wrong_credential',
        ForbiddenException::NOT_OWNER => 'not_owner',
        ForbiddenException::DEMO      => 'demo_site',
        ForbiddenException::LISTING_BLOCKED => 'listing_blocked',
    ];

    /** code => [status, title]. Only code => status is the contract; titles may change. */
    public const CATALOGUE = [
        'invalid_json'           => [400, 'The request body is not valid JSON.'],
        'invalid_cursor'         => [400, 'The cursor is not valid for this request.'],
        'invalid_header'         => [400, 'A request header is not valid.'],
        'unsupported_grant_type' => [400, 'The grant type is not supported.'],
        'invalid_request'        => [400, 'The token request is not valid.'],
        'invalid_grant'          => [400, 'The credentials or refresh token are not valid.'],
        'invalid_scope'          => [400, 'A requested scope is not valid.'],
        'unauthorized'           => [401, 'A valid credential is required.'],
        'token_expired'          => [401, 'The access token has expired.'],
        'session_required'       => [401, 'A signed-in session and a valid page token are required.'],
        'forbidden'              => [403, 'This credential may not use this endpoint.'],
        'wrong_credential'       => [403, 'This endpoint needs another kind of credential.'],
        'banned'                 => [403, 'This account or address is banned.'],
        'feature_disabled'       => [403, 'The site has this feature switched off.'],
        'insufficient_scope'     => [403, 'This credential lacks the scope this endpoint needs.'],
        'not_owner'              => [403, 'Only the owner may change this resource.'],
        'listing_blocked'        => [403, 'The listing is blocked.'],
        'api_disabled'           => [403, 'The API is switched off on this site.'],
        'demo_site'              => [403, 'This is a demo site, so this action is switched off.'],
        'cross_origin'           => [403, 'Session calls must come from the site\'s own pages.'],
        'not_found'              => [404, 'Not found.'],
        'method_not_allowed'     => [405, 'This method is not allowed here.'],
        'conflict'               => [409, 'The request conflicts with the current state.'],
        'already_reviewed'       => [409, 'The user has already rated this listing.'],
        'idempotency_in_flight'  => [409, 'A request with this Idempotency-Key is still running.'],
        'precondition_failed'    => [412, 'The resource has changed.'],
        'too_large'              => [413, 'The request body is too large.'],
        'unsupported_media_type' => [415, 'The request body has an unsupported content type.'],
        'validation_failed'      => [422, 'The request is not valid.'],
        'idempotency_key_reused' => [422, 'This Idempotency-Key was used for a different request.'],
        'listing_limit'          => [422, 'The listing limit is reached.'],
        'insufficient_credits'   => [422, 'Not enough credits to publish the listing.'],
        'page_too_deep'          => [422, 'The page is past the deepest page a list reaches.'],
        'rate_limited'           => [429, 'Too many requests.'],
        'login_blocked'          => [429, 'Too many failed sign-ins.'],
        'too_many_failures'      => [429, 'Too many failed attempts from this address.'],
        'server_error'           => [500, 'The request could not be handled.'],
        'maintenance'            => [503, 'The site is down for maintenance.'],
    ];

    /**
     * @api The codes an `errors[]` entry may carry. A plugin may add `ext_<slug>_<name>` codes;
     * any other is answered as `invalid` and logged.
     */
    public const FIELD_CODES = [
        'type', 'enum', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'format',
        'minItems', 'maxItems', 'minProperties', 'required', 'additionalProperties',
        'invalid', 'unknown', 'taken', 'mismatch', 'limit', 'rejected',
        'out_of_stock', 'not_buyable', 'unavailable', 'too_many_open', 'too_many_free', 'not_listed',
        'account_needed',
    ];

    /** Core service reasons that answer as another field code. */
    private const FIELD_REASONS = [
        'too_long'      => 'maxLength',
        'too_short'     => 'minLength',
        'too_large'     => 'invalid',
        'too_fast'      => 'rejected',
        'refused'       => 'rejected',
        'listing_limit' => 'limit',
        'empty'         => 'minItems',
        'qty'           => 'maximum',
        'unknown_user'  => 'rejected',
        'too_small'     => 'minimum',
        'nothing_to_pay' => 'rejected',
        'already_placed' => 'rejected',
    ];

    private function __construct()
    {
    }

    /**
     * A problem answer for a catalogued or plugin code. An unknown code is a logged 500, so a
     * typo cannot invent a status.
     *
     * @api
     *
     * @param array<string,mixed> $extra more members, e.g. `errors`
     */
    public static function make(string $code, string $detail = '', array $extra = []): Response
    {
        $entry = self::CATALOGUE[$code] ?? self::pluginCode($code);
        if ($entry === null) {
            error_log('api: unknown problem code ' . $code . '; answered as server_error.');
            $code  = 'server_error';
            $entry = self::CATALOGUE[$code];
        }
        [$status, $title] = $entry;
        $body = ['type' => self::TYPE_BASE . $code, 'title' => $title, 'status' => $status];
        if ($detail !== '') {
            $body['detail'] = $detail;
        }
        $body['code'] = $code;

        return new Response($status, $body + $extra);
    }

    /**
     * A plugin's code from `api_problem_codes` (code => [status 400-599, title]), or null.
     *
     * @return array{0:int,1:string}|null
     */
    private static function pluginCode(string $code): ?array
    {
        if (preg_match(self::PLUGIN_CODE, $code) !== 1) {
            return null;
        }
        $entry = ((array) osc_apply_filter('api_problem_codes', []))[$code] ?? null;
        if (!is_array($entry) || !is_int($entry[0] ?? null) || $entry[0] < 400 || $entry[0] > 599 || !is_string($entry[1] ?? null)) {
            return null;
        }

        return [$entry[0], $entry[1]];
    }

    /**
     * 422 with one entry per failed field. An entry without `in` is about the body.
     *
     * @api
     *
     * @param array<int,array{pointer:string,code:string,message:string,in?:string}> $errors
     */
    public static function validation(array $errors): Response
    {
        $errors = array_map(static fn (array $error): array => array_replace($error, ['code' => self::fieldCode($error['code'])]) + ['in' => 'body'], $errors);
        $detail = '';
        if ($errors !== []) {
            // A fragment such as "must be a number" is about the field; a whole sentence names it already.
            $field  = ctype_lower(substr($errors[0]['message'], 0, 1)) ? ltrim(str_replace('/', '.', $errors[0]['pointer']), '.') : '';
            $detail = ($field === '' ? '' : $field . ' ') . rtrim($errors[0]['message'], '.') . '.';
        }

        return self::make('validation_failed', $detail, ['errors' => array_values($errors)]);
    }

    /**
     * A field error code from FIELD_CODES or a plugin's `ext_` code. Any other is logged and
     * answered as `invalid`.
     */
    public static function fieldCode(string $code): string
    {
        if (in_array($code, self::FIELD_CODES, true) || preg_match(self::PLUGIN_CODE, $code) === 1) {
            return $code;
        }
        if (isset(self::FIELD_REASONS[$code])) {
            return self::FIELD_REASONS[$code];
        }
        error_log('api: unknown field error code ' . $code . '; answered as invalid.');

        return 'invalid';
    }

    /**
     * Shown text as plain text: tags out, entities decoded.
     */
    public static function text(string $html): string
    {
        return trim(html_entity_decode(\mindstellar\utility\Sanitize::stripTags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * 422 from the errors a core service refused with. Their messages are shown text, so tags
     * come out and entities are decoded.
     *
     * @param array<int,array{pointer:string,code:string,message:string}> $errors
     */
    public static function refused(array $errors): Response
    {
        $clean = [];
        foreach ($errors as $error) {
            $message = self::text($error['message']);
            if ($message !== '') {
                $clean[] = ['message' => $message] + $error;
            }
        }

        return $clean === [] ? self::rejected('') : self::validation($clean);
    }

    /**
     * A core service's refusal as a problem: 403, 404, 409, 429, or 422 with its reason.
     */
    public static function fromRefusal(RefusedException $e): Response
    {
        return match (true) {
            $e instanceof NotFoundException  => self::make('not_found', $e->getMessage()),
            $e instanceof ConflictException  => self::make($e->reason() === ConflictException::ALREADY_REVIEWED ? 'already_reviewed' : 'conflict', $e->getMessage()),
            $e instanceof ForbiddenException && $e->reason() === MessagePolicy::BLOCKED
                => self::make('forbidden', $e->getMessage())->withBodyMember('title', 'This conversation is blocked, so no message can be sent.'),
            $e instanceof ForbiddenException => self::make(self::REFUSALS[$e->reason()] ?? 'forbidden', $e->getMessage()),
            $e instanceof BlockedException   => self::make($e->isRateLimit() ? 'rate_limited' : 'login_blocked', $e->getMessage())->withHeader('Retry-After', (string) $e->retryAfter()),
            $e instanceof InvalidException   => self::validation($e->errors()),
            default                          => self::rejected($e->getMessage()),
        };
    }

    /**
     * 422 from the messages a core action answers with when it refuses, one per line, as
     * UserActions and ItemActions return them.
     *
     * @param string $pointer the member they are about, '' for the request as a whole
     */
    public static function rejected(string $messages, string $pointer = ''): Response
    {
        $errors = [];
        foreach (preg_split('/\R/', $messages) ?: [] as $line) {
            $line = trim(html_entity_decode(\mindstellar\utility\Sanitize::stripTags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($line !== '') {
                $errors[] = ['pointer' => $pointer, 'code' => 'rejected', 'message' => $line, 'in' => 'body'];
            }
        }
        if ($errors === []) {
            $errors[] = ['pointer' => $pointer, 'code' => 'rejected', 'message' => 'The request was refused.', 'in' => 'body'];
        }

        return self::make('validation_failed', $errors[0]['message'], ['errors' => $errors]);
    }

    /**
     * 401. Every refusal of a presented token answers the same, so a caller cannot tell a
     * missing key from a wrong secret or a revoked key.
     */
    public static function unauthorized(bool $tokenPresented = true): Response
    {
        return self::make('unauthorized', 'A valid API key or access token is required.')
            ->withHeader('WWW-Authenticate', $tokenPresented ? 'Bearer error="invalid_token"' : 'Bearer');
    }

    public static function insufficientScope(string $scope): Response
    {
        return self::make('insufficient_scope', 'This endpoint needs the ' . $scope . ' scope.')
            ->withHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="' . $scope . '"');
    }

    /**
     * @param string[] $allowed
     */
    public static function methodNotAllowed(array $allowed): Response
    {
        $list = implode(', ', $allowed);

        return self::make('method_not_allowed', 'Use ' . $list . ' for this endpoint.')->withHeader('Allow', $list);
    }

    public static function maintenance(): Response
    {
        return self::make('maintenance', 'Try again later.')->withHeader('Retry-After', '900');
    }
}

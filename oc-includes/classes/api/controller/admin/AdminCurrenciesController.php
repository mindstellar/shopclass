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

namespace mindstellar\api\controller\admin;

use mindstellar\api\ApiCall;
use mindstellar\api\ApiServices;
use mindstellar\api\ProblemException;
use mindstellar\api\Response;
use mindstellar\api\serializer\LocationSerializer;
use mindstellar\currency\CurrencyCode;
use mindstellar\currency\CurrencyService;
use mindstellar\security\Demo;

/**
 * `/admin/currencies`: the currency screen's writes, through CurrencyService. Answers carry
 * `offered`, whether sellers may price new listings in it.
 */
final class AdminCurrenciesController
{
    private CurrencyService $currencies;

    public function __construct(private ApiServices $api)
    {
        $this->currencies = $api->currencies();
    }

    public function create(ApiCall $call): Response
    {
        Demo::refuse();
        $input = $call->input();
        $code  = $this->currencies->create((string) $input['code'], (string) $input['name'], (string) ($input['symbol'] ?? ''), isset($input['decimals']) ? (int) $input['decimals'] : null);

        return $this->api->created($call, $this->currency($code), 'admin/currencies/' . $code);
    }

    public function show(ApiCall $call): Response
    {
        $code = self::code($call->args());
        ProblemException::found($this->currencies->find($code), 'currency');

        return Response::ok($this->currency($code));
    }

    public function update(ApiCall $call): Response
    {
        Demo::refuse();
        $code  = self::code($call->args());
        $input = $call->input();
        $this->currencies->update(
            $code,
            array_key_exists('name', $input) ? (string) $input['name'] : null,
            array_key_exists('symbol', $input) ? (string) $input['symbol'] : null,
            isset($input['decimals']) ? (int) $input['decimals'] : null,
            array_key_exists('offered', $input) ? (bool) $input['offered'] : null
        );

        return Response::ok($this->currency($code));
    }

    public function delete(ApiCall $call): Response
    {
        Demo::refuse();
        $this->currencies->delete(self::code($call->args()));

        return Response::noContent();
    }

    /**
     * @return array<string,mixed>
     */
    private function currency(string $code): array
    {
        return (new LocationSerializer())->currency((array) $this->currencies->find($code)) + ['offered' => $this->currencies->isOffered($code)];
    }

    /**
     * @param array<string,string> $args
     *
     * @throws ProblemException 404 for anything but a three-letter code
     */
    private static function code(array $args): string
    {
        return ProblemException::found(CurrencyCode::normalize((string) ($args['code'] ?? '')), 'currency');
    }
}

<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Core's HttpClient with no network: records each request and answers with a status, or throws
 * HttpException when the status is 0 or the handler throws.
 */

declare(strict_types=1);

use mindstellar\http\HttpClient;
use mindstellar\http\HttpException;

final class FakeHttp implements HttpClient
{
    /** @var array<int,array{method:string,url:string,headers:array<string,string>,body:?string,options:array<string,mixed>}> */
    public array $requests = [];

    /** @param int|callable $answer a status, or a callable getting the request and returning one */
    public function __construct(private $answer = 200)
    {
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null, array $options = []): array
    {
        $request          = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'options' => $options];
        $this->requests[] = $request;
        $status           = is_callable($this->answer) ? ($this->answer)($request) : $this->answer;
        if ($status === 0) {
            throw new HttpException('Connection refused');
        }

        return ['status' => $status, 'headers' => [], 'body' => ''];
    }
}

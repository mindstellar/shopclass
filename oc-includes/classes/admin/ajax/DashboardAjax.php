<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\ajax;

use mindstellar\admin\dashboard\Dashboard;
use mindstellar\utility\AjaxResponse;
use Params;

/**
 * Saves the signed-in admin's own dashboard, and draws one widget. Moderators may call both, so what
 * they may see is checked again here on every call.
 */
final class DashboardAjax extends AjaxHandler
{
    private const JSON_DEPTH = 4;

    /** One of `layout`, `reset` or `chart`. */
    public function save(): void
    {
        if (Params::getServerParam('REQUEST_METHOD') !== 'POST') {
            self::fail(405, _m('Probable invalid request.'));

            return;
        }
        $given = array_values(array_filter(['layout', 'reset', 'chart'], static fn (string $name): bool => Params::existParam($name)));
        match (count($given) === 1 ? $given[0] : '') {
            'layout' => $this->saveLayout(),
            'reset'  => $this->reset(),
            'chart'  => $this->saveChart(),
            default  => self::fail(400, _m('Probable invalid request.')),
        };
    }

    /** The body of one widget. A missing widget and one this admin may not see look the same. */
    public function widget(): void
    {
        if (Params::getServerParam('REQUEST_METHOD') !== 'GET') {
            self::fail(405, _m('Probable invalid request.'));

            return;
        }
        $id   = Params::getParamString('id');
        $html = self::draw(new Dashboard(), $id);
        if ($html !== null) {
            self::ok(['id' => $id, 'html' => $html]);
        }
    }

    private function saveLayout(): void
    {
        $rows = self::json('layout');
        if ($rows === null || !array_is_list($rows)) {
            self::fail(400, _m('Probable invalid request.'), 'layout');

            return;
        }
        [$admin, $moderator] = osc_admin_notice_viewer();
        self::ok(['widgets' => (new Dashboard())->saveLayout($admin, $moderator, $rows)]);
    }

    private function reset(): void
    {
        if (Params::getParamString('reset') !== '1') {
            self::fail(400, _m('Probable invalid request.'), 'reset');

            return;
        }
        [$admin, $moderator] = osc_admin_notice_viewer();
        self::ok(['widgets' => (new Dashboard())->reset($admin, $moderator)]);
    }

    private function saveChart(): void
    {
        $in = self::json('chart');
        if ($in === null) {
            self::fail(400, _m('Probable invalid request.'), 'chart');

            return;
        }
        [$admin, $moderator] = osc_admin_notice_viewer();
        $dashboard = new Dashboard();
        $saved     = $dashboard->saveChart($admin, $moderator, $in);
        if ($saved['problem'] !== null) {
            $saved['problem']['status'] === 404
                ? self::notFound()
                : self::fail($saved['problem']['status'], $saved['problem']['error'], $saved['problem']['field']);

            return;
        }
        $html = self::draw($dashboard, 'activity');
        if ($html !== null) {
            self::ok(['widgets' => $saved['widgets'], 'html' => $html]);
        }
    }

    /** The widget's markup, or null when the error answer was already sent. */
    private static function draw(Dashboard $dashboard, string $id): ?string
    {
        [$admin, $moderator] = osc_admin_notice_viewer();
        try {
            $html = $dashboard->render($id, $admin, $moderator);
        } catch (\Throwable $e) {
            error_log('Dashboard: the widget "' . $id . '" failed: ' . $e->getMessage());
            self::fail(500, __('This widget could not load.'));

            return null;
        }
        if ($html === null) {
            self::notFound();
        }

        return $html;
    }

    /**
     * @return array<mixed>|null null when the field is not a JSON list or object
     */
    private static function json(string $name): ?array
    {
        $data = json_decode(Params::getParamString($name, false, false, false), true, self::JSON_DEPTH);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function ok(array $data): void
    {
        // A plugin's stray byte must not empty the whole answer.
        AjaxResponse::json(['ok' => 1] + $data, flags: JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function notFound(): void
    {
        self::fail(404, __('This widget could not load.'));
    }

    private static function fail(int $status, string $error, string $field = ''): void
    {
        AjaxResponse::json(['ok' => 0] + ($field === '' ? [] : ['field' => $field]) + ['error' => $error], $status);
    }
}

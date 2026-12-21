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

namespace mindstellar\admin\ajax;

use mindstellar\admin\AdminNotices;
use mindstellar\admin\NoticeParts;
use mindstellar\utility\AjaxResponse;
use Params;

/**
 * Hide and Show on a notice, for the signed-in admin only. The panel comes back rendered by the server.
 */
final class NoticeAjax extends AjaxHandler
{
    public function hide(): void
    {
        $this->change('hide');
    }

    public function show(): void
    {
        $this->change('show');
    }

    private function change(string $how): void
    {
        if (Params::getServerParam('REQUEST_METHOD') !== 'POST') {
            AjaxResponse::json(array('error' => _m('Probable invalid request.')), 405);

            return;
        }
        $id      = Params::getParamString('id');
        [$admin, $moderator] = osc_admin_notice_viewer();
        $service = AdminNotices::getInstance();
        $locked  = false;
        if ($how === 'hide') {
            $found  = array_filter($service->view($admin, $moderator)->active, static fn ($n): bool => $n->id === $id);
            $locked = $found !== [] && !reset($found)->canHide();
        }
        $ok = match (true) {
            $locked         => false,
            $how === 'hide' => $service->hide($admin, $moderator, $id),
            default         => $service->show($admin, $id),
        };
        $view = osc_admin_notices();

        $reply = array(
            'ok'       => $ok ? 1 : 0,
            'count'    => $view->count(),
            'action'   => $view->actionCount(),
            'critical' => count($view->critical()),
            'hidden'   => count($view->hidden),
            'name'     => osc_admin_bell_name($view->count(), $view->actionCount()),
            'panel'    => NoticeParts::render(NoticeParts::PANEL),
            'band'     => NoticeParts::render(NoticeParts::BAND),
        );
        if ($locked) {
            AjaxResponse::json($reply + array('reason' => 'critical', 'error' => __('This notice cannot be hidden.')), 403);

            return;
        }
        AjaxResponse::json($reply);
    }
}

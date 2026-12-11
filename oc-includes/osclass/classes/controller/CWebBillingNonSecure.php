<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\billing\Billing;
use mindstellar\billing\Buyer;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestAccount;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderActions;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\Returns;
use mindstellar\container\Container;
use mindstellar\exception\BlockedException;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\security\Captcha;
use mindstellar\security\Csrf;
use mindstellar\utility\AjaxResponse;

/**
 * The billing routes that need no sign-in: the payment provider's server callback, a guest's
 * checkout post and order pages, and the return posts of an owner or a key holder. A guest order
 * opens by its key alone, and every refusal of a guest page is the same 404 page.
 *
 * Class CWebBillingNonSecure
 */
class CWebBillingNonSecure extends BaseModel
{
    /** Action => method. */
    private const ACTIONS = [
        'callback'       => 'callback',
        'guest_checkout' => 'guestCheckout',
        'guest_order'    => 'guestOrder',
        'guest_document' => 'guestDocument',
        'guest_pay'      => 'guestPay',
        'guest_cancel'   => 'guestCancel',
        'guest_account'  => 'guestAccount',
        'guest_claim'    => 'guestClaim',
        'return_ask'     => 'returnAsk',
        'return_withdraw' => 'returnWithdraw',
    ];

    /**
     * Boots the base controller and fires the `init_billing_non_secure` hook.
     */
    public function __construct()
    {
        parent::__construct();
        osc_run_hook('init_billing_non_secure');
    }

    //Business Layer...
    /**
     * Dispatches the gateway callback and the guest actions; every other action 404s.
     *
     * @return void
     */
    public function doModel()
    {
        $method = self::ACTIONS[$this->action] ?? null;
        if ($method === null) {
            $this->do404();

            return;
        }

        $this->$method();
    }

    /**
     * Resolve the gateway, hand it the request, and act on what it reports -- then
     * answer with the exact same short body no matter what happened. No matching
     * order, a mismatched amount and a genuine success all have to look identical
     * from the outside, or the response itself becomes a way to probe whether an
     * order exists.
     *
     * The status code is the one exception, and a deliberate one: a callback core
     * could not process at all (no gateway registered -- typically billing switched
     * off) answers 503 so the provider retries, rather than 200, which it would read
     * as delivered and never send again. Every outcome core did decide on, including
     * a deliberate ignore, still answers 200 -- the body never changes, so the code
     * alone reveals nothing about any particular order.
     *
     * @return never
     */
    private function callback()
    {
        $gatewayId = Params::getParamString('gateway');

        // Raw, unpurified: a gateway's signature or reference token must reach
        // handleCallback() byte-for-byte, and HTMLPurifier would otherwise be free
        // to rewrite it.
        $payload = Params::getParamsAsArray('', false);

        $contentType = (string) Params::getServerParam('CONTENT_TYPE');
        if (stripos($contentType, 'json') !== false) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            if (is_array($decoded)) {
                $payload['raw'] = $decoded;
            }
        }

        $result = Billing::handleCallback($gatewayId, $payload);

        header('Content-Type: text/plain; charset=UTF-8');
        http_response_code($result->isRetryable() ? 503 : 200);
        echo 'OK';
        exit;
    }

    /**
     * A guest places an order from the theme's checkout. Fields: `email`, `order` (JSON, the API's
     * OrderInput), `request_id`, the captcha answer and the CSRF fields. Answers JSON: 201, 422, 429 or 403.
     */
    private function guestCheckout(): never
    {
        self::sendPrivateHeaders();
        if (strtoupper((string) Params::getServerParam('REQUEST_METHOD')) !== 'POST') {
            header('Allow: POST');
            self::json(405, self::errors('', 'method', _m('Send the order with POST.')));
        }
        $csrf = (new Csrf())->status();
        if ($csrf !== 'ok') {
            self::json(403, self::errors('', 'csrf', Csrf::refusal($csrf)));
        }
        if (!GuestOrders::enabled()) {
            self::json(403, self::errors('', 'guest_off', _m('Sign in to place an order.')));
        }

        try {
            GuestOrders::attempt(get_ip());
            $guest = Buyer::guest(Params::getParamString('email', false, false, false));
            $order = json_decode(Params::getParamString('order', false, false, false), true);
            $order = GoodsCheckout::readOrder(is_array($order) ? $order : []);
            if (!Captcha::passes()) {
                throw new InvalidException('/captcha', 'required', Captcha::failMessage());
            }
            $placed = Container::root()->get(GoodsCheckout::class)->placeGuest(
                $guest,
                get_ip(),
                $order['lines'],
                $order['address'],
                $order['shipping_method'],
                $order['gateway'],
                $order['note'],
                $order['coupon'],
                $order['fields'],
                Params::getParamString('request_id', false, false, false)
            );
        } catch (InvalidException $e) {
            self::json(422, ['errors' => $e->errors()]);
        } catch (BlockedException $e) {
            header('Retry-After: ' . $e->retryAfter());
            self::json(429, ['detail' => $e->getMessage()]);
        }

        self::json(201, [
            'order'     => ['id' => $placed['order']->getId(), 'number' => Receipts::number($placed['order'])],
            'order_url' => OrderLink::page($placed['order'], OrderLink::held($placed['order'])),
            'next'      => ['kind' => $placed['next']->getKind(), 'payload' => $placed['next']->getPayload()],
        ]);
    }

    /**
     * Core's page for a guest order, opened by its key.
     */
    private function guestOrder(): void
    {
        $this->showOrder($this->linkedOrder(Params::getParamInt('id')) ?? $this->gone());
    }

    /**
     * The invoice or credit note of a guest order, by the document's id and the order's key.
     */
    private function guestDocument(): void
    {
        $document = DocumentStore::find(Params::getParamInt('id')) ?? $this->gone();
        $order    = $this->linkedOrder($document->orderId) ?? $this->gone();
        self::sendPrivateHeaders();
        DocumentPage::render($document, OrderLink::page($order, OrderLink::held($order)), _m('Back to your order'));
    }

    /**
     * Start paying a pending guest card order again, from its page.
     */
    private function guestPay(): void
    {
        $order = $this->postedOrder();
        $back  = OrderLink::page($order, OrderLink::held($order));
        try {
            $next = OrderActions::payAgainByLink($order);
        } catch (BlockedException|ConflictException|NotFoundException $e) {
            osc_add_flash_warning_message($e->getMessage());
            $this->redirectTo($back);

            return;
        }
        if ($next->isRedirect()) {
            $this->redirectTo($next->getPayload());

            return;
        }
        $this->showOrder($order, $next->getPayload());
    }

    /**
     * Cancel a pending guest bank transfer or cash on delivery order, from its page.
     */
    private function guestCancel(): void
    {
        $order = $this->postedOrder();
        try {
            OrderActions::cancelByBuyer($order);
            osc_add_flash_ok_message(sprintf(_m('Order %s is cancelled'), Receipts::number($order)));
        } catch (ConflictException|NotFoundException) {
            osc_add_flash_warning_message(_m('Only an unpaid bank transfer or cash on delivery order can be cancelled'));
        }
        $this->redirectTo(OrderLink::page($order, OrderLink::held($order)));
    }

    /**
     * Mail a guest the link that makes or joins their account, from their order page. The page
     * then says "Check your e-mail" whether or not a mail went out.
     */
    private function guestAccount(): void
    {
        $order = $this->postedOrder();
        GuestAccount::offer($order);
        $this->redirectTo(OrderLink::withQuery(OrderLink::page($order, OrderLink::held($order)), 'account=sent'));
    }

    /**
     * The page the account mail links to: one button, so only its post makes the account or
     * joins the orders. Nobody is signed in; a new account goes on to set its password.
     */
    private function guestClaim(): void
    {
        $token = Params::getParamString('t', false, false, false);
        $order = GuestAccount::opened($token) ?? $this->gone();
        $done  = '';
        if (strtoupper((string) Params::getServerParam('REQUEST_METHOD')) === 'POST') {
            osc_csrf_check();
            $finished = GuestAccount::finish($order, (int) osc_logged_user_id());
            if ($finished['result'] === GuestAccount::CREATED || $finished['result'] === GuestAccount::SIGN_IN) {
                self::sendPrivateHeaders();
                $this->redirectTo($finished['url'] !== '' ? $finished['url'] : osc_user_login_url(osc_core_url('billing_guest_claim', ['t' => $token])));

                return;
            }
            $done = $finished['result'];
        }
        self::sendPrivateHeaders();
        $this->_exportVariableToView('guestClaimToken', $token);
        $this->_exportVariableToView('guestClaimDone', $done);
        $heading = match ($done) {
            GuestAccount::JOINED => _m('Your orders are in your account'),
            GuestAccount::NONE   => _m('We could not finish your account'),
            default              => _m('Finish your account'),
        };
        osc_gui_view('', osc_base_path() . 'oc-includes/osclass/gui/billing/guest-claim-content.php', [
            'heading' => $heading,
            'title'   => $heading . ' — ' . osc_page_title(),
        ]);
    }

    /**
     * The buyer asks to return units: `line[id]` ticks a line, `qty[id]` says how many, plus `reason` and `note`.
     * A refused ask goes back with the reason.
     */
    private function returnAsk(): void
    {
        $order = $this->actingOrder();
        $qty   = Params::getParamArray('qty', false, false, false);
        $lines = [];
        foreach (array_keys(Params::getParamArray('line', false, false, false)) as $lineId) {
            $lines[] = ['line_id' => $lineId, 'qty' => $qty[$lineId] ?? null];
        }
        $refused = true;
        try {
            Returns::requestFrom($order, [
                'lines'  => $lines,
                'reason' => Params::getParamString('reason'),
                'note'   => Params::getParamString('note', false, false, false),
            ]);
            osc_add_flash_ok_message(_m('Your return request is sent. The shop replies by e-mail.'));
            $refused = false;
        } catch (InvalidException $e) {
            osc_add_flash_warning_message(implode(' ', array_unique(array_column($e->errors(), 'message'))));
        } catch (ConflictException|NotFoundException $e) {
            osc_add_flash_warning_message($e->getMessage());
        }
        $this->redirectTo($this->orderPage($order, $refused));
    }

    /**
     * The buyer takes back return `n` before the shop answers it.
     */
    private function returnWithdraw(): void
    {
        $order = $this->actingOrder();
        try {
            Returns::withdraw($order, Params::getParamInt('n'));
            osc_add_flash_ok_message(_m('You withdrew your return request.'));
        } catch (ConflictException|NotFoundException $e) {
            osc_add_flash_warning_message($e->getMessage());
        }
        $this->redirectTo($this->orderPage($order, false));
    }

    /**
     * The order a return post names, once its CSRF token passes and the owner is signed in or the
     * post holds the order's key.
     */
    private function actingOrder(): Order
    {
        self::sendPrivateHeaders();
        if (strtoupper((string) Params::getServerParam('REQUEST_METHOD')) !== 'POST') {
            $this->gone();
        }
        osc_csrf_check();
        $id     = Params::getParamInt('id');
        $order  = $id > 0 ? OrderStore::find($id) : null;
        $key    = Params::getParamString('key', false, false, false);
        $access = $order === null ? null : OrderAccess::of($order, (int) osc_logged_user_id(), false, $key);
        if ($order === null || $access === null || !$access->canAct()) {
            $this->gone();
        }
        if ($access->byLink()) {
            OrderLink::grant($order, $key);
        }

        return $order;
    }

    /**
     * Where a return post goes back to: a guest order's page with its key, else the theme's order
     * page, else core's return page. $form opens the form again.
     */
    private function orderPage(Order $order, bool $form): string
    {
        if ($order->isGuest()) {
            $url = OrderLink::page($order, OrderLink::held($order));
        } else {
            $url = OrderLink::themePage($order->getId()) ?? osc_core_url('billing_return', ['id' => $order->getId()]);
        }

        return $form ? OrderLink::withQuery($url, 'return=1') . '#osc-return' : $url;
    }

    /**
     * The guest order a pay, cancel or account post names, once its CSRF token and key pass.
     */
    private function postedOrder(): Order
    {
        if (strtoupper((string) Params::getServerParam('REQUEST_METHOD')) !== 'POST') {
            $this->gone();
        }
        osc_csrf_check();

        return $this->linkedOrder(Params::getParamInt('id')) ?? $this->gone();
    }

    /**
     * The guest order $id when the request's `key` opens it, else null. A sign-in opens nothing
     * here. The key is held for the request, so the page's links pass it on.
     */
    private function linkedOrder(int $id): ?Order
    {
        $order = $id > 0 ? OrderStore::find($id) : null;
        $key   = Params::getParamString('key', false, false, false);
        if ($order === null || !OrderAccess::of($order, 0, false, $key)->byLink()) {
            return null;
        }
        OrderLink::grant($order, $key);

        return $order;
    }

    /**
     * @param string $checkoutHtml a gateway's own pay form, shown above the order
     */
    private function showOrder(Order $order, string $checkoutHtml = ''): void
    {
        self::sendPrivateHeaders();
        $this->_exportVariableToView('guestOrder', $order);
        $this->_exportVariableToView('guestOrderKey', Params::getParamString('key', false, false, false));
        $this->_exportVariableToView('guestPlaced', Params::getParamString('placed') === '1');
        $this->_exportVariableToView('checkoutHtml', $checkoutHtml);
        $heading = sprintf(_m('Order %s'), Receipts::number($order));
        osc_run_hook('before_html');
        osc_gui_view('', osc_base_path() . 'oc-includes/osclass/gui/billing/guest-order-content.php', [
            'heading' => $heading,
            'title'   => $heading . ' — ' . osc_page_title(),
        ]);
        Session::getInstance()->_clearVariables();
        osc_run_hook('after_html');
    }

    /**
     * The one page every refused guest link gets, with a 404.
     */
    private function gone(): never
    {
        http_response_code(404);
        self::sendPrivateHeaders();
        $heading = _m('This link no longer works');
        osc_gui_view('', osc_base_path() . 'oc-includes/osclass/gui/billing/guest-gone-content.php', [
            'heading' => $heading,
            'title'   => $heading . ' — ' . osc_page_title(),
        ]);
        exit;
    }

    /**
     * @return array{errors:list<array{pointer:string,code:string,message:string}>}
     */
    private static function errors(string $pointer, string $code, string $message): array
    {
        return ['errors' => [['pointer' => $pointer, 'code' => $code, 'message' => $message]]];
    }

    /**
     * @param array<string,mixed> $body
     */
    private static function json(int $status, array $body): never
    {
        AjaxResponse::json($body, $status);
        exit;
    }

    private static function sendPrivateHeaders(): void
    {
        foreach (OrderLink::PRIVATE_HEADERS as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    //hopefully generic...

    /**
     * Every page here prints itself, so there is no theme view to load.
     *
     * @param string $file
     *
     * @return void
     */
    public function doView($file)
    {
    }
}

/* file end: ./oc-includes/osclass/classes/controller/CWebBillingNonSecure.php */

<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\admin\ListPaging;
use mindstellar\auth\Actor;
use mindstellar\billing\Billing;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Feature;
use mindstellar\billing\FeatureRegistry;
use mindstellar\billing\ItemUpgradeStore;
use mindstellar\billing\ListingCheckout;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderActions;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PackageStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Wallet;
use mindstellar\exception\ConflictException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingStore;

/**
 * The buyer-facing side of billing: wallet, checkout, orders, and featuring a listing.
 *
 * Every action needs a logged-in user (see CWebBillingNonSecure for the one route that
 * cannot) and every action but the pay step refuses when billing is switched off, so
 * nothing here has to repeat that check itself.
 *
 * Class CWebBilling
 */
class CWebBilling extends WebSecBaseModel
{
    /** Rows per page of the wallet ledger and the orders list. */
    private const PER_PAGE = 25;

    /** upgradeState(): the item does not currently hold the feature. */
    private const HELD_NOT = 'not_held';
    /** upgradeState(): held, with a live expiration -- extendable. */
    private const HELD_LIVE = 'live';
    /** upgradeState(): held forever -- nothing to extend. */
    private const HELD_PERMANENT = 'permanent';

    /** decideUpgrade(): not held (or a lapsed hold) -- spend() runs as a fresh grant. */
    private const DECISION_PROCEED = 'proceed';
    /** decideUpgrade(): held, live, and worth topping up. */
    private const DECISION_EXTEND = 'extend';
    /** decideUpgrade(): held forever -- refuse, nothing to extend. */
    private const DECISION_REFUSE_PERMANENT = 'refuse_permanent';
    /** decideUpgrade(): held and live, but not a duration to extend (item.bump's cooldown). */
    private const DECISION_REFUSE_HELD = 'refuse_held';

    /**
     * Theme view => core fallback, for the pages a theme may not know about yet.
     * See doView().
     */
    private const FALLBACK_VIEWS = array(
        'user-billing-wallet.php' => 'wallet-content.php',
        'user-billing-buy.php'    => 'buy-content.php',
        'user-billing-orders.php' => 'orders-content.php',
        'user-billing-publish.php' => 'publish-content.php',
        'user-billing-return.php' => 'return-content.php',
    );

    /**
     * Theme view => registered render-target id, for doView()'s middle
     * resolution step (a theme's own user-custom.php, given the content).
     */
    private const RENDER_TARGETS = array(
        'user-billing-wallet.php' => 'billing/wallet',
        'user-billing-buy.php'    => 'billing/buy',
        'user-billing-orders.php' => 'billing/orders',
        'user-billing-publish.php' => 'billing/publish',
        'user-billing-return.php' => 'billing/return',
    );

    /**
     * Boots the secured base controller, bounces the visitor home when billing is off,
     * and fires the `init_billing` hook. The pay step stays open, so a listing held before
     * billing was switched off can still be published, for free.
     */
    public function __construct()
    {
        parent::__construct();

        if (!osc_billing_enabled() && $this->action !== 'publish') {
            osc_add_flash_error_message(_m('Billing is not available on this site'));
            $this->redirectTo(osc_home_url());
        }

        osc_run_hook('init_billing');
    }

    //Business Layer...
    /**
     * Dispatches the billing action; anything unrecognised falls through to the wallet.
     *
     * @return void
     */
    public function doModel()
    {
        // A shop has no credits or pay step; only the order pages stay.
        if (osc_is_shop_mode() && !in_array($this->action, array('orders', 'receipt', 'document', 'cancel', 'return'), true)) {
            $this->do404();

            return;
        }
        $this->redirectShopperHome();

        switch ($this->action) {
            case ('buy'):
                $this->buyView();
                break;
            case ('checkout'):
                $this->checkoutPost();
                break;
            case ('orders'):
                $this->ordersView();
                break;
            case ('receipt'):
                $this->receiptView();
                break;
            case ('document'):
                $this->documentView();
                break;
            case ('cancel'):
                $this->cancelPost();
                break;
            case ('return'):
                $this->returnView();
                break;
            case ('upgrade'):
                $this->upgradePost();
                break;
            case ('account_upgrade'):
                $this->accountUpgradePost();
                break;
            case ('publish'):
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                    $this->publishPost();
                } else {
                    $this->publishView();
                }
                break;
            default:
                $this->walletView();
                break;
        }
    }

    /**
     * Balance, account upgrades and ledger history: a theme's own user-billing-wallet.php,
     * or core's gui/billing/wallet-content.php.
     *
     * @return void
     */
    private function walletView()
    {
        $userId = osc_logged_user_id();
        $page   = ListPaging::page('pageNum');
        $offset = ListPaging::start($page, self::PER_PAGE);

        $this->_exportVariableToView('balance', Wallet::balance($userId));
        $this->_exportVariableToView('entries', Wallet::history($userId, self::PER_PAGE, $offset));
        $this->_exportVariableToView('total', Wallet::historyCount($userId));
        $this->_exportVariableToView('pageNum', $page);
        $this->_exportVariableToView('perPage', self::PER_PAGE);
        $this->doView('user-billing-wallet.php');
    }

    /**
     * The enabled packages and the configured gateways, for a buyer to choose from.
     *
     * @return void
     */
    private function buyView()
    {
        $this->_exportVariableToView('packages', PackageStore::enabled());
        $this->_exportVariableToView('gateways', osc_billing_gateways());
        $this->doView('user-billing-buy.php');
    }

    /**
     * The user's own orders.
     *
     * @return void
     */
    private function ordersView()
    {
        $userId = osc_logged_user_id();
        $page   = ListPaging::page('pageNum');
        $offset = ListPaging::start($page, self::PER_PAGE);

        $this->_exportVariableToView('orders', OrderStore::forUser($userId, self::PER_PAGE, $offset));
        $this->_exportVariableToView('total', OrderStore::searchCount(array('user_id' => $userId)));
        $this->_exportVariableToView('pageNum', $page);
        $this->_exportVariableToView('perPage', self::PER_PAGE);
        $this->doView('user-billing-orders.php');
    }

    /**
     * The printable invoice or credit note of one of the user's own orders. Anyone else's, or
     * an unknown number, is a 404.
     *
     * @return void
     */
    private function documentView()
    {
        $document = DocumentStore::find(Params::getParamInt('id'));
        if ($document === null || !DocumentPage::canView($document, (int) osc_logged_user_id(), false)) {
            $this->do404();

            return;
        }

        DocumentPage::render($document, osc_billing_orders_url(), _m('Back to your orders'));
    }

    /**
     * The printable receipt for one of the user's own paid or refunded orders. Anyone
     * else's order, or an order with no receipt, is a 404.
     *
     * @return void
     */
    private function receiptView()
    {
        $order = OrderStore::find(Params::getParamInt('id'));
        if ($order === null || !Receipts::canView($order, (int) osc_logged_user_id(), false)) {
            $this->do404();

            return;
        }

        Receipts::render($order, osc_billing_orders_url(), _m('Back to your orders'));
    }

    /**
     * Core's return page for one of the user's own orders, for themes with no order page of their
     * own: the return's status and the form. Anyone else's order, or returns switched off, is a 404.
     *
     * @return void
     */
    private function returnView()
    {
        $order = OrderAccess::resolve(Params::getParamInt('id'), (int) osc_logged_user_id())?->order();
        if ($order === null || !ReturnPolicy::shown($order)) {
            $this->do404();

            return;
        }

        $this->_exportVariableToView('returnOrder', $order);
        $this->doView('user-billing-return.php');
    }

    /**
     * Cancel one of the user's own orders still waiting for a payment made outside the site. A
     * listing it paid for stays held.
     *
     * @return void
     */
    private function cancelPost()
    {
        osc_csrf_check();

        $order = OrderAccess::resolve(Params::getParamInt('id'), (int) osc_logged_user_id())?->order();
        if ($order === null) {
            osc_add_flash_error_message(_m('That order no longer exists'));
        } else {
            try {
                OrderActions::cancelByBuyer($order);
                osc_add_flash_ok_message(sprintf(_m('Order %s is cancelled'), Receipts::number($order)));
            } catch (ConflictException) {
                osc_add_flash_warning_message(_m('Only an unpaid bank transfer or cash on delivery order can be cancelled'));
            }
        }

        $this->redirectTo(osc_billing_orders_url());
    }

    /**
     * Start a checkout for a package.
     *
     * The package id is the only thing about the price that comes from the browser --
     * the amount, currency and credits are read from the package row, never trusted
     * from the request. A package that has since been disabled or removed, or a
     * gateway that cannot take the package's currency, both fail the same honest way:
     * back to the buy page with a flash message, not a broken checkout.
     *
     * @return void
     */
    private function checkoutPost()
    {
        osc_csrf_check();

        $userId    = osc_logged_user_id();
        $packageId = Params::getParamInt('packageId');
        $gatewayId = Params::getParamString('gateway');

        $package = PackageStore::find($packageId);
        if ($package === null || empty($package['b_enabled'])) {
            osc_add_flash_error_message(_m('That package is no longer available'));
            $this->redirectTo($this->url('buy'));
        }

        $available = PaymentGatewayRegistry::getInstance()->available((string) $package['s_currency']);
        if (!isset($available[$gatewayId])) {
            osc_add_flash_error_message(_m('That payment method is not available'));
            $this->redirectTo($this->url('buy'));
        }

        $order = OrderStore::create(
            $userId,
            $gatewayId,
            (int) $package['i_amount'],
            (string) $package['s_currency'],
            (int) $package['i_credits']
        );

        $intent = Billing::checkout($order);
        if ($intent === null) {
            osc_add_flash_error_message(_m('That payment method is not available right now. Try again or choose another.'));
            $this->redirectTo($this->url('buy'));
        }

        if ($intent->isRedirect()) {
            $this->redirectTo($intent->getPayload());
        }

        // A rendered (non-redirect) intent, e.g. the offline gateway's instructions,
        // is shown on the buy page itself rather than a dedicated screen of its own.
        $this->_exportVariableToView('checkoutHtml', $intent->getPayload());
        $this->_exportVariableToView('order', $order);
        $this->_exportVariableToView('packages', PackageStore::enabled());
        $this->_exportVariableToView('gateways', osc_billing_gateways());
        $this->doView('user-billing-buy.php');
    }

    /**
     * Feature or upgrade one of the user's own listings.
     *
     * 'feature' defaults to listing.premium so links minted before this route took
     * other features keep working unchanged. Whatever the request names, it is
     * validated against the item-scoped allow-list before it ever reaches
     * Billing::spend() -- a feature id is attacker-reachable input, and only a
     * feature a site has explicitly marked Feature::SCOPE_ITEM may be spent this
     * way (see FeatureRegistry::register()'s 'scope' key).
     *
     * @return void
     */
    private function upgradePost()
    {
        osc_csrf_check();

        $userId    = osc_logged_user_id();
        $itemId    = Params::getParamInt('itemId');
        $featureId = Params::getParamString('feature');
        if ($featureId === '') {
            $featureId = 'listing.premium';
        }

        if (!in_array($featureId, self::itemScopedFeatureIds(), true)) {
            osc_add_flash_error_message(_m('That upgrade is not available'));
            $this->redirectTo(osc_user_list_items_url());
        }

        $item = Item::getInstance()->findByPrimaryKey($itemId);
        if (empty($item) || (int) $item['fk_i_user_id'] !== $userId) {
            osc_add_flash_error_message(_m('That listing does not belong to you'));
            $this->redirectTo(osc_user_list_items_url());
        }

        // A feature id in the allow-list is simply unregistered when its own
        // *_enabled preference is off -- listing.premium included, now that it
        // follows the same split as every other feature here.
        $feature = FeatureRegistry::getInstance()->get($featureId);
        if ($feature === null) {
            osc_add_flash_error_message(_m('This upgrade is not available right now'));
            $this->redirectTo(osc_user_list_items_url());
        }

        $refusal = ListingPolicy::maySpendOn($item, $feature->needsLive());
        if ($refusal !== ListingPolicy::ALLOWED) {
            osc_add_flash_warning_message(ListingPolicy::spendRefusal($refusal));
            $this->redirectTo(osc_user_list_items_url());
        }

        $decision = self::decideUpgrade($featureId, $feature, $item);

        if ($decision === self::DECISION_REFUSE_PERMANENT) {
            osc_add_flash_warning_message(_m('This listing already has that upgrade, permanently -- there is nothing to extend'));
            $this->redirectTo(osc_user_list_items_url());
        }

        if ($decision === self::DECISION_REFUSE_HELD) {
            osc_add_flash_warning_message(_m('This listing already has that upgrade'));
            $this->redirectTo(osc_user_list_items_url());
        }

        if ($featureId === 'item.bump' && osc_billing_bump_paused($userId, true)) {
            osc_add_flash_warning_message(osc_billing_bump_paused_message($userId));
            $this->redirectTo(osc_user_list_items_url());
        }

        $extending = $decision === self::DECISION_EXTEND;

        $spent = Billing::spend($userId, $featureId, array(
            'itemId'   => $itemId,
            'ref_type' => 'item',
            'ref_id'   => $itemId,
        ));

        if ($spent) {
            $message = $extending
                ? sprintf(_m('%s extended on this listing'), $feature->getLabel())
                : sprintf(_m('%s applied to this listing'), $feature->getLabel());
            osc_add_flash_ok_message($message);
        } elseif ($featureId === 'item.bump' && osc_billing_bump_paused($userId, true)) {
            osc_add_flash_warning_message(osc_billing_bump_paused_message($userId));
        } else {
            // The listing may have been blocked or taken offline since the check above.
            $row     = ListingStore::find($itemId, array('*'));
            $refusal = $row === null ? ListingPolicy::ALLOWED : ListingPolicy::maySpendOn($row, $feature->needsLive());
            if ($refusal !== ListingPolicy::ALLOWED) {
                osc_add_flash_warning_message(ListingPolicy::spendRefusal($refusal));
            } else {
                self::notEnoughCreditsFlash();
            }
        }

        $this->redirectTo(osc_user_list_items_url());
    }

    /**
     * Buy an upgrade for the user's own account, such as an extra listing slot. Only a
     * feature osc_account_upgrade_offers() lists right now can be bought here.
     *
     * @return void
     */
    private function accountUpgradePost()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirectTo(osc_billing_wallet_url());
        }
        osc_csrf_check();

        $userId    = (int) osc_logged_user_id();
        $featureId = Params::getParamString('feature');
        $offer     = self::accountOffer($featureId, $userId);
        if ($offer === null) {
            osc_add_flash_error_message(_m('That upgrade is not available'));
            $this->redirectTo(osc_billing_wallet_url());
        }

        if (Billing::spend($userId, $featureId, array('ref_type' => 'user', 'ref_id' => $userId))) {
            osc_add_flash_ok_message(sprintf(_m('%s added to your account'), osc_esc_html((string) $offer['label'])));
            if ($featureId === 'listing.slot' && Params::getParamString('next') === 'post') {
                $this->redirectTo(osc_item_post_url());
            }
        } elseif (osc_user_credits($userId) >= (int) $offer['credits']) {
            // The credits were there, so the grant refused it: a second purchase of a one-time upgrade.
            osc_add_flash_warning_message(_m('You already have this upgrade'));
        } else {
            self::notEnoughCreditsFlash();
        }

        $this->redirectTo(osc_billing_wallet_url());
    }

    /**
     * The pay step of a held listing: its price, the seller's balance and how to pay.
     *
     * @param array<string,mixed> $extra more view variables, e.g. a gateway's in-page instructions
     *
     * @return void
     */
    private function publishView(array $extra = array())
    {
        $userId = (int) osc_logged_user_id();
        $itemId = Params::getParamInt('itemId');
        try {
            $state = ListingCheckout::state($itemId, $userId);
        } catch (ForbiddenException $e) {
            osc_add_flash_error_message(_m('That listing does not belong to you'));
            $this->redirectTo(osc_user_list_items_url());

            return;
        }

        $this->_exportVariableToView('item', array(
            'id'    => $itemId,
            'title' => ListingCheckout::title($itemId),
            'url'   => $state['quote']['live'] ? osc_item_url_from_item(Item::getInstance()->findByPrimaryKey($itemId)) : '',
        ));
        $this->_exportVariableToView('state', $state);
        $this->_exportVariableToView('packages', ListingCheckout::packagesFor($state['quote']['shortfall']));
        $this->_exportVariableToView('gateways', ListingCheckout::gateways());
        foreach ($extra as $key => $value) {
            $this->_exportVariableToView($key, $value);
        }
        $this->doView('user-billing-publish.php');
    }

    /**
     * Pay for a held listing: with credits already in the wallet (`do=credits`), or by
     * starting an order for a package (`do=order`). Amounts come from the package and the
     * quote, never from the request.
     *
     * @return void
     */
    private function publishPost()
    {
        osc_csrf_check();

        $userId = (int) osc_logged_user_id();
        $itemId = Params::getParamInt('itemId');
        $back   = osc_billing_publish_url($itemId);

        try {
            switch (Params::getParamString('do')) {
                case 'credits':
                    $this->publishWithCredits($itemId, $userId);
                    break;
                case 'order':
                    $started = ListingCheckout::startOrder(
                        $itemId,
                        $userId,
                        Params::getParamInt('packageId'),
                        Params::getParamString('gateway')
                    );
                    if ($started['next']->isRedirect()) {
                        $this->redirectTo($started['next']->getPayload());
                    }
                    // A gateway that can show its instructions again gets them on the pay step, so a reload places no second order.
                    if (PaymentGatewayRegistry::getInstance()->instructions($started['order']) !== null) {
                        $this->redirectTo($back);
                    }
                    $this->publishView(array('checkoutHtml' => $started['next']->getPayload(), 'order' => $started['order']));

                    return;
            }
        } catch (ForbiddenException $e) {
            osc_add_flash_error_message($e->getMessage() !== '' ? $e->getMessage() : _m('That listing does not belong to you'));
            $this->redirectTo(osc_user_list_items_url());
        } catch (InvalidException | ConflictException $e) {
            osc_add_flash_error_message($e->getMessage());
        }

        $this->redirectTo($back);
    }

    /**
     * Spend the seller's credits on the listing and send them where it now is: the listing
     * when it is live, My listings when it waits for validation or the admin.
     *
     * @throws ForbiddenException when the listing is not the user's
     */
    private function publishWithCredits(int $itemId, int $userId): void
    {
        try {
            $result = ListingCheckout::publish($itemId, Actor::user($userId));
        } catch (ForbiddenException | ConflictException $e) {
            throw $e;
        } catch (Throwable $e) {
            error_log(sprintf('Billing: listing #%d could not be published with credits: %s', $itemId, $e->getMessage()));
            osc_add_flash_error_message(_m('This listing could not be published. Try again later.'));

            return;
        }
        if ($result['reason'] === 'insufficient_credits') {
            osc_add_flash_error_message(_m('You do not have enough credits to publish this listing.'));

            return;
        }
        if (in_array($result['reason'], array('refused', 'spam'), true)) {
            osc_add_flash_error_message(_m('This site does not allow this listing to be published. Contact the site owner.'));

            return;
        }

        $live = $result['landing'] === ListingCheckout::LANDING_LIVE;
        if ($result['reason'] === 'not_held') {
            osc_add_flash_info_message(_m('This listing is already published'));
        } elseif ($result['landing'] === ListingCheckout::LANDING_VALIDATION) {
            osc_add_flash_ok_message(_m('Check your inbox to validate your listing'));
        } elseif ($result['landing'] === ListingCheckout::LANDING_MODERATION) {
            osc_add_flash_ok_message(_m('Your listing will be published after an admin approves it.'));
        } else {
            osc_add_flash_ok_message(_m('Your listing has been published'));
        }
        $this->redirectTo($live ? osc_item_url_from_item(Item::getInstance()->findByPrimaryKey($itemId)) : osc_user_list_items_url());
    }

    /**
     * The flash a spend that the wallet could not cover shows, with a link to buy credits.
     */
    private static function notEnoughCreditsFlash(): void
    {
        osc_add_flash_error_message(sprintf(
            _m('Not enough credits for this upgrade. <a href="%s">Buy more credits</a>'),
            osc_esc_html(osc_billing_buy_url())
        ));
    }

    /**
     * The offer for $featureId when $userId may buy it now and it is an account upgrade, else null.
     * The feature id comes from the request, so only a listed, registered account feature passes.
     *
     * @return array<string,mixed>|null
     */
    private static function accountOffer(string $featureId, int $userId): ?array
    {
        $offered = array_column(osc_account_upgrade_offers($userId), null, 'feature');
        $feature = isset($offered[$featureId]) ? FeatureRegistry::getInstance()->get($featureId) : null;

        return $feature !== null && $feature->getScope() === Feature::SCOPE_USER ? $offered[$featureId] : null;
    }

    /**
     * Feature ids reachable through this route: every feature a site has marked
     * Feature::SCOPE_ITEM, built-in or plugin-registered. Anything else -- a
     * user-scoped feature like listing.slot included -- is refused before it
     * reaches Billing::spend(), no matter what the request names.
     *
     * @return string[]
     */
    private static function itemScopedFeatureIds(): array
    {
        $ids = array();
        foreach (FeatureRegistry::getInstance()->all() as $id => $feature) {
            if ($feature->getScope() === Feature::SCOPE_ITEM) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether to let a purchase through as a fresh grant, extend a live hold, or
     * refuse -- and if it refuses, why.
     *
     * A held-but-live duration feature (a highlight or a premium spot about to
     * lapse) is the case this exists to allow: a seller topping it up before it
     * runs out is a better outcome than making them wait for it to lapse first,
     * which is why upgradeState() == HELD_LIVE is not a blanket refusal. Two
     * exceptions stay refused: a permanent hold has nothing to extend, and
     * item.bump's hold is not a benefit at all -- it is the cooldown that stops
     * a listing being re-bumped to the top on a timer, so a feature that does
     * not consume a duration stays refused while its row is live.
     *
     * @param string               $featureId
     * @param Feature              $feature
     * @param array<string,mixed>  $item      the t_item row
     *
     * @return string one of the self::DECISION_* constants
     */
    private static function decideUpgrade(string $featureId, Feature $feature, array $item): string
    {
        $state = self::upgradeState($featureId, $item);

        if ($state === self::HELD_NOT) {
            return self::DECISION_PROCEED;
        }
        if ($state === self::HELD_PERMANENT) {
            return self::DECISION_REFUSE_PERMANENT;
        }

        return $feature->getConsumes() === Feature::CONSUMES_DURATION
            ? self::DECISION_EXTEND
            : self::DECISION_REFUSE_HELD;
    }

    /**
     * Whether $item currently holds $featureId, and whether that hold is live
     * (has an expiration still ahead of it) or permanent (nothing to extend).
     *
     * listing.premium reads the item row's own columns -- it predates
     * t_item_upgrade and still lives directly on t_item. dt_premium_expiration,
     * not b_premium alone, decides "still held": the flag stays set from the
     * moment it lapses until the hourly sweep runs, and reading the flag alone
     * would refuse to re-feature the listing for that entire window.
     *
     * @param string              $featureId
     * @param array<string,mixed> $item      the t_item row
     *
     * @return string one of the self::HELD_* constants
     */
    private static function upgradeState(string $featureId, array $item): string
    {
        if ($featureId === 'listing.premium') {
            if (empty($item['b_premium'])) {
                return self::HELD_NOT;
            }
            $expiresAt = $item['dt_premium_expiration'] ?? null;
            if ($expiresAt === null) {
                return self::HELD_PERMANENT;
            }

            return $expiresAt > date('Y-m-d H:i:s') ? self::HELD_LIVE : self::HELD_NOT;
        }

        $itemId = (int) $item['pk_i_id'];
        if (!ItemUpgradeStore::has($itemId, $featureId)) {
            return self::HELD_NOT;
        }

        return ItemUpgradeStore::expiresAt($itemId, $featureId) === null ? self::HELD_PERMANENT : self::HELD_LIVE;
    }

    /**
     * Absolute URL of a billing page, or of the billing route itself when $action is empty.
     *
     * @param string $action
     *
     * @return string
     */
    private function url(string $action = ''): string
    {
        $prefix = \mindstellar\language\LanguagePrefixes::prefixOf((string) osc_current_user_locale());

        return \mindstellar\language\LanguagePrefixes::url('?page=billing' . ($action === '' ? '' : '&action=' . $action), $prefix, false);
    }

    //hopefully generic...

    /**
     * Three-step resolution, in order:
     *   1. the active theme ships $file itself (e.g. user-billing-wallet.php) --
     *      it fully owns the page;
     *   2. else, unless the theme declares a chrome pair, the theme's user-custom.php
     *      renders the registered billing render target, the same way it already
     *      renders a plugin's page (see CWebCustom::doModel());
     *   3. else osc_gui_view(): the theme's own chrome around core's content
     *      partial when the theme exposes a chrome pair, otherwise core's shell.
     *      The bundled theme is an external repository (see
     *      osc_current_web_theme_path()) and may not carry any of the above yet,
     *      but a site must not be left with a dead wallet/buy/orders page.
     *
     * @param string $file Theme view name, e.g. user-billing-wallet.php
     *
     * @return void
     */
    public function doView($file)
    {
        osc_run_hook('before_html');

        if (isset(self::FALLBACK_VIEWS[$file])) {
            if ($this->themeProvides($file)) {
                osc_current_web_theme_path($file);
            } elseif (!$this->themeDeclaresChrome() && $this->themeProvides('user-custom.php')) {
                $this->_exportVariableToView('file', self::RENDER_TARGETS[$file]);
                Params::setParam('in_user_menu', true);
                osc_current_web_theme_path('user-custom.php');
            } else {
                osc_gui_view(
                    '',
                    osc_base_path() . 'oc-includes/osclass/gui/billing/' . self::FALLBACK_VIEWS[$file],
                    $this->fallbackPageOptions($file)
                );
            }
        } else {
            osc_current_web_theme_path($file);
        }

        Session::getInstance()->_clearVariables();
        osc_run_hook('after_html');
    }

    /**
     * Whether the site's *active* theme supplies $file directly. Deliberately not
     * osc_current_web_theme_path()'s own check -- that walks on to a parent theme and
     * then to the internal gui/storefront theme, either of which could exist without
     * having ever heard of billing, and would render blank instead of falling through
     * to core's fallback.
     *
     * @param string $file
     *
     * @return bool
     */
    private function themeProvides(string $file): bool
    {
        return file_exists(WebThemes::getInstance()->getCurrentThemePath() . $file);
    }

    /**
     * Whether the theme asks for the credits pages inside its chrome rather than its
     * user-custom.php: it declares 'account-layout' or chrome with 'account' => true. A probed header.php and
     * footer.php are not that request, and neither is chrome declared for other pages.
     *
     * @return bool
     */
    private function themeDeclaresChrome(): bool
    {
        $declared = osc_theme_supports('chrome');

        return ((is_array($declared) && !empty($declared['account'])) || \mindstellar\theme\AccountLayout::enabled())
            && osc_theme_has_chrome();
    }

    /**
     * Heading and tab title for a core-rendered billing page. The partials no
     * longer print their own <h1>: the heading belongs to whatever wraps them,
     * so the theme's chrome and core's shell can each place it their own way.
     *
     * @param string $file
     *
     * @return array<string,string>
     */
    private function fallbackPageOptions(string $file): array
    {
        $headings = array(
            'user-billing-wallet.php' => _m('Credits'),
            'user-billing-buy.php'    => _m('Buy credits'),
            'user-billing-orders.php' => _m('Your orders'),
            'user-billing-publish.php' => _m('Publish your listing'),
            'user-billing-return.php' => _m('Return items'),
        );
        $heading  = $headings[$file] ?? '';

        return array(
            'account' => substr($file, 5, -4),
            'heading' => $heading,
            'title'   => trim($heading . ' — ' . osc_page_title(), ' —'),
            'tone'    => 'info',
        );
    }
}

/* file end: ./oc-includes/osclass/classes/controller/CWebBilling.php */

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
 * The webhook edit screen and the pause e-mail say that a paused endpoint keeps its events.
 * Usage: php tests/models/api/api-webhooks-kept-screen.php
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-doubles.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\security\AddressGuard;
use mindstellar\utility\DeferredMail;
use mindstellar\utility\SystemClock;
use mindstellar\webhook\Delivery;
use mindstellar\webhook\Dispatcher;
use mindstellar\webhook\Endpoint;
use mindstellar\webhook\Events;
use mindstellar\webhook\WebhookEndpointStore;
use mindstellar\webhook\WebhookService;

$admin = api_admin_boot('osc_models_api_webhooks_kept_screen');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('admin_theme', 'modern');
osc_set_preference('contactEmail', 'admin@example.com');
osc_set_preference('mailserver_mail_from', 'noreply@example.com');
osc_set_preference('pageTitle', 'Acme');
osc_set_preference('dateFormat', 'Y-m-d');
osc_set_preference('timeFormat', 'H:i');
require_once __DIR__ . '/../../lib/admin-shell.php';
$_SERVER['REMOTE_ADDR'] = '192.0.2.73';
test_sign_in_admin(api_admin_seed_admin($admin, 'root'));

$store   = new WebhookEndpointStore();
$clock   = new SystemClock();
$guard   = new AddressGuard(null, true);
$service = new WebhookService($store, Events::fromHooks(), $guard, new Dispatcher($store, Events::fromHooks(), $clock, [Dispatcher::class, 'enqueue']), $clock);
$emit    = static fn (): string => (new Dispatcher($store, Events::fromHooks(), $clock, [Dispatcher::class, 'enqueue']))->emit('listing.created', ['id' => 1]);
$ep      = $service->create('http://127.0.0.1/hook', ['listing.created'], '', true, 1)[0];
$pause   = static function () use ($store, $ep): void {
    for ($i = 0; $i < Endpoint::PAUSE_AFTER; $i++) {
        $store->change($ep->id(), static fn (Endpoint $e): Endpoint => $e->withFailure('HTTP 500', time()));
    }
};
/** The edit screen of the endpoint, drawn. */
$screen = static fn (): string => test_admin_request(static function (): void {
    (new class () extends CAdminSettingsApi {
        use StopsAtRedirect;
    })->doModel();
}, 'settings', 'api', [], ['webhook' => $ep->id()])['html'];
/** The text of the element at $xpath, or null when there is none. */
$text = static function (string $html, string $xpath): ?string {
    $node = test_html_xpath($html)->query($xpath)->item(0);

    return $node === null ? null : $node->textContent;
};
$callout = static fn (string $html): ?string => $text($html, '//*[contains(concat(" ", @class, " "), " api-webhook-paused ")]');
$keptLine = static fn (string $html): ?string => $text($html, '//*[@id="api-webhook-kept"]');

harness_section('an endpoint that is on shows no paused line');
$html = $screen();
pin('no callout, no kept line', [null, null], [$callout($html), $keptLine($html)]);

harness_section('a paused endpoint with kept events');
$pause();
$emit();
$html = $screen();
check('the callout still says it is paused', str_contains((string) $callout($html), 'Paused: 8 deliveries failed in a row'), (string) $callout($html));
check('one event reads in the singular', preg_match('/^1 event is kept until \d{4}-\d\d-\d\d \d\d:\d\d\. Switch the endpoint on to send it\.$/', (string) $keptLine($html)) === 1, (string) $keptLine($html));
$emit();
$line = (string) $keptLine($screen());
check('two in the plural, with the time', preg_match('/^2 events are kept until \d{4}-\d\d-\d\d \d\d:\d\d\. Switch the endpoint on to send them\.$/', $line) === 1, $line);

harness_section('a pause reason with markup in it');
$store->change($ep->id(), static fn (Endpoint $e): Endpoint => Endpoint::fromStored($e->id(), ['paused_reason' => '<b>x</b>'] + $e->toStored(), $e->version()));
$html = $screen();
check('is shown as text', str_contains((string) $callout($html), 'Paused: <b>x</b>.'), (string) $callout($html));
pin('and draws no element', 0, test_html_xpath($html)->query('//*[contains(concat(" ", @class, " "), " api-webhook-paused ")]//b')->length);

harness_section('a paused endpoint with nothing kept');
$admin->query("DELETE FROM {$p}t_job_queue");
$html = $screen();
check('it is still paused', $callout($html) !== null, (string) $callout($html));
pin('no kept line', null, $keptLine($html));

harness_section('the pause e-mail');
$sent = [];
DeferredMail::during(static fn () => Delivery::mailPaused($store->find($ep->id())), static function (array $params) use (&$sent): void {
    $sent[] = $params;
});
check('goes out with the 24 hours sentence', count($sent) === 1 && str_contains($sent[0]['body'] ?? '', 'Events are kept for 24 hours, up to 1,000.'), (string) ($sent[0]['body'] ?? ''));

exit(harness_result());

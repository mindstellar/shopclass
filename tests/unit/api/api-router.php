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
 * The API route table and the kernel dispatch: matching, 404 vs 405, plugin routes and replacement rules.
 * Usage: php tests/unit/api/api-router.php
 */

require_once __DIR__ . '/../../lib/api-boot.php';

use mindstellar\api\ApiCall;
use mindstellar\api\ApiServices;
use mindstellar\api\http\CachePolicy;
use mindstellar\api\Kernel;
use mindstellar\api\Request;
use mindstellar\api\Response;
use mindstellar\api\RouteSpec;
use mindstellar\api\routing\Router;
use mindstellar\api\schema\Validator;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\ApiSettings;
use mindstellar\apikey\Credential;
use mindstellar\apikey\CredentialStore;
use mindstellar\apikey\Scopes;
use mindstellar\apikey\StoredKey;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

osc_set_preference('rewriteEnabled', '1');

$validator = new Validator(['Thing' => ['type' => 'object']]);
$logged    = [];
$log       = static function (string $m) use (&$logged): void {
    $logged[] = $m;
};

$handler = static fn (ApiCall $call): Response => Response::ok(['args' => $call->args()]);
$none    = ['handler' => $handler, 'auth' => RouteSpec::AUTH_NONE];
$core    = [
    'GET '                             => $none,
    'GET listings'                     => $none,
    'GET listings/{id}'                => $none,
    'DELETE listings/{id}'             => $none,
    'GET categories/{slug}'            => $none,
    'GET listings/{id}/photos/{photo}' => $none,
    'GET openapi.json'                 => $none,
];

harness_section('RouteSpec');
$spec = new RouteSpec('get', '/listings/{id}/', ['handler' => $handler, 'scope' => 'listings:read']);
pin('method upper, path trimmed', 'GET listings/{id}', $spec->key());
pin('auth defaults to public', RouteSpec::AUTH_PUBLIC, $spec->auth());
pin('{id} matches digits', ['id' => '12'], $spec->match('listings/12'));
pin('{id} refuses letters', null, $spec->match('listings/abc'));
$slug = new RouteSpec('GET', 'c/{slug}', ['handler' => $handler]);
pin('{slug} takes the already decoded segment as it is', ['slug' => 'a%20b'], $slug->match('c/a%20b'));
pin('{slug} does not cross a slash', null, $slug->match('c/a/b'));
pin('a dotted static segment matches', [], (new RouteSpec('GET', 'openapi.json', ['handler' => $handler]))->match('openapi.json'));
$bad = static function (string $method, string $path, array $spec) use ($validator): string {
    try {
        (new RouteSpec($method, $path, $spec))->check($validator);
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return 'accepted';
};
pin('an unknown method is refused', 'TRACE x: unsupported method.', $bad('TRACE', 'x', ['handler' => $handler]));
pin('an unknown auth level is refused', 'GET x: unknown auth level root.', $bad('GET', 'x', ['handler' => $handler, 'auth' => 'root']));
pin('a route without a handler is refused', 'GET x: no handler.', $bad('GET', 'x', []));
pin('a path with a space is refused', 'GET x y: invalid path.', $bad('GET', 'x y', ['handler' => $handler]));
pin('a write cannot be public', 'POST x: a write cannot be public; use user, admin, or none for a throttled sign-in.', $bad('POST', 'x', ['handler' => $handler, 'auth' => RouteSpec::AUTH_PUBLIC]));
pin('a write with no auth given is admin only', [RouteSpec::AUTH_ADMIN, RouteSpec::AUTH_ADMIN], [
    (new RouteSpec('POST', 'x', ['handler' => $handler]))->auth(), (new RouteSpec('DELETE', 'x', ['handler' => $handler]))->auth(),
]);
pin('a write may need no credential, for a throttled sign-in', RouteSpec::AUTH_NONE, (new RouteSpec('POST', 'x', ['handler' => $handler, 'auth' => RouteSpec::AUTH_NONE]))->auth());
pin('a dot-dot path is refused', 'GET x/../y: invalid path.', $bad('GET', 'x/../y', ['handler' => $handler]));
pin('a schema keyword outside the subset is refused when checked', 'GET x: body schema: unsupported keyword oneOf.', $bad('GET', 'x', ['handler' => $handler, 'body' => ['oneOf' => []]]));
pin('a $ref that does not resolve is refused when checked', 'GET x: query schema: unknown reference #/components/schemas/Nope.', $bad('GET', 'x', ['handler' => $handler, 'query' => ['$ref' => '#/components/schemas/Nope']]));
pin('a $ref that resolves is accepted', 'accepted', $bad('GET', 'x', ['handler' => $handler, 'body' => ['$ref' => '#/components/schemas/Thing']]));
$missing = new RouteSpec('GET', 'x', ['handler' => ['NoSuch\\Controller', 'show']]);
check('a [class, method] handler is not loaded when the route is built', !class_exists('NoSuch\\Controller', false));
pin('a missing handler class is refused by check()', 'GET x: no handler.', $bad('GET', 'x', ['handler' => ['NoSuch\\Controller', 'show']]));
pin('a missing handler class fails on its first call', 'LogicException', (static function () use ($missing): string {
    try {
        $missing->call(new Request('GET', 'v1/x'), Credential::anonymous(), []);
    } catch (\LogicException $e) {
        return 'LogicException';
    }

    return 'answered';
})());

final class InstanceController
{
    private int $calls = 0;

    public function show(): Response
    {
        return Response::ok(['calls' => ++$this->calls]);
    }
}
$route = new RouteSpec('GET', 'x', ['handler' => [InstanceController::class, 'show']]);
$route->call(new Request('GET', 'v1/x'), Credential::anonymous(), []);
pin('a [class, method] handler gets one instance, made on the first call', 2, $route->call(new Request('GET', 'v1/x'), Credential::anonymous(), [])->body()['data']['calls']);

final class KitController
{
    public function __construct(private string $kit)
    {
    }

    public function show(): Response
    {
        return Response::ok(['kit' => $this->kit]);
    }
}
$built   = [];
$factory = static function (string $class) use (&$built): object {
    $built[] = $class;

    return new $class('site kit');
};
$route = new RouteSpec('GET', 'x', ['handler' => [KitController::class, 'show']], $factory);
pin('a handler factory builds the instance', 'site kit', $route->call(new Request('GET', 'v1/x'), Credential::anonymous(), [])->body()['data']['kit']);
$withKit = new Router($validator, ['GET kit' => ['handler' => [KitController::class, 'show'], 'auth' => RouteSpec::AUTH_NONE]], $log, $factory);
$withKit->addPlugin('GET', 'ext/acme/thing', ['plugin' => 'acme'] + ['handler' => [InstanceController::class, 'show'], 'auth' => RouteSpec::AUTH_NONE]);
$built = [];
$withKit->match('GET', 'kit')->route()->call(new Request('GET', 'v1/kit'), Credential::anonymous(), []);
$plugin = $withKit->match('GET', 'ext/acme/thing')->route()->call(new Request('GET', 'v1/ext/acme/thing'), Credential::anonymous(), []);
pin('the router hands core handlers to the factory, and builds plugin classes with no arguments', [[KitController::class], 1], [$built, $plugin->body()['data']['calls']]);
pin('RouteSpec::read() is a public read with its 200 and problem answers', [
    'auth' => RouteSpec::AUTH_PUBLIC, 'scope' => Scopes::PUBLIC_READ, 'tags' => ['Things'],
    'responses' => [200 => ['$ref' => '#/components/schemas/Thing'], 404 => ['$ref' => '#/components/schemas/Problem']],
], array_intersect_key(
    RouteSpec::read(handler: [KitController::class, 'show'], tag: 'Things', summary: 'A thing', response: 'Thing', errors: [404]),
    ['auth' => 1, 'scope' => 1, 'tags' => 1, 'responses' => 1]
));

harness_section('Router');
$router = new Router($validator, $core);
pin('the version root matches', [], $router->match('GET', '')->args());
pin('a static path matches', 'GET listings', $router->match('GET', 'listings')->route()->key());
pin('an id route gives its args', ['id' => '7', 'photo' => '3'], $router->match('GET', 'listings/7/photos/3')->args());
pin('HEAD is answered by the GET route', 'GET listings/{id}', $router->match('HEAD', 'listings/7')->route()->key());
pin('a method the path lacks does not match', null, $router->match('POST', 'listings/7'));
pin('methodsFor lists GET, DELETE and HEAD', ['GET', 'DELETE', 'HEAD'], $router->methodsFor('listings/7'));
pin('an unknown path has no methods', [], $router->methodsFor('nothing'));
$coreTable = new Router(new Validator(\mindstellar\api\schema\Schema::components()), Router::core());
$routeTable = [];
$adminTable = [];
foreach ($coreTable->all() as $key => $route) {
    $line = $route->auth() . ' ' . ($route->scope() ?? '-');
    if (str_contains($key, ' admin/')) {
        $adminTable[$key] = $line;
    } else {
        $routeTable[$key] = $line;
    }
}
ksort($routeTable);
ksort($adminTable);
pin('the core table needs no database; every route names its auth and scope', [
    'DELETE account/addresses/{address}' => 'user addresses:write',
    'DELETE account/alerts/{id}'        => 'user alerts:write',
    'DELETE account/conversations/{id}/block' => 'user conversations:write',
    'DELETE account/keys/{id}'          => 'user account:write',
    'DELETE account/push-subscriptions/{browser}' => 'user conversations:write',
    'DELETE account/sessions/{session}' => 'user account:write',
    'DELETE account/wishlist/{listing}' => 'user wishlist:write',
    'DELETE comments/{id}'              => 'user comments:write',
    'DELETE listings/{id}'              => 'user listings:delete',
    'DELETE listings/{id}/photos/{photo}' => 'user listings:write',
    'GET '                              => 'public listings:read',
    'GET account'                       => 'user account:read',
    'GET account/addresses'             => 'user addresses:read',
    'GET account/alerts'                => 'user alerts:read',
    'GET account/alerts/{id}'           => 'user alerts:read',
    'GET account/cart'                  => 'user cart:read',
    'GET account/conversations'         => 'user conversations:read',
    'GET account/conversations/{id}'    => 'user conversations:read',
    'GET account/conversations/{id}/messages' => 'user conversations:read',
    'GET account/keys'                  => 'user account:write',
    'GET account/keys/{id}'             => 'user account:write',
    'GET account/listings'              => 'user account:read',
    'GET account/orders'                => 'user orders:read',
    'GET account/orders/{id}'           => 'user orders:read',
    'GET account/sessions'              => 'user account:read',
    'GET account/wishlist'              => 'user wishlist:read',
    'GET auth/session'                  => 'user account:read',
    'GET cart/quote'                    => 'public listings:read',
    'GET categories'                    => 'public listings:read',
    'GET categories/{category}'         => 'public listings:read',
    'GET cities'                        => 'public listings:read',
    'GET cities/{id}/areas'             => 'public listings:read',
    'GET comments/{id}'                 => 'public listings:read',
    'GET countries'                     => 'public listings:read',
    'GET countries/{code}/regions'      => 'public listings:read',
    'GET currencies'                    => 'public listings:read',
    'GET custom-fields'                 => 'public listings:read',
    'GET forms/listing'                 => 'public listings:read',
    'GET guest/orders/{id}'             => 'none -',
    'GET listings'                      => 'public listings:read',
    'GET listings/{id}'                 => 'public listings:read',
    'GET listings/{id}/comments'        => 'public listings:read',
    'GET listings/{id}/photos'          => 'public listings:read',
    'GET listings/{id}/photos/{photo}'  => 'public listings:read',
    'GET listings/{id}/related'         => 'public listings:read',
    'GET menus'                         => 'public listings:read',
    'GET openapi.json'                  => 'none -',
    'GET pages'                         => 'public listings:read',
    'GET pages/{page}'                  => 'public listings:read',
    'GET regions/{id}/cities'           => 'public listings:read',
    'GET search/categories'             => 'public listings:read',
    'GET search/suggest'                => 'public listings:read',
    'GET seo'                           => 'public listings:read',
    'GET users/{id}'                    => 'public listings:read',
    'GET users/{id}/listings'           => 'public listings:read',
    'PATCH account'                     => 'user account:write',
    'PATCH listings/{id}'               => 'user listings:write',
    'POST account/addresses'            => 'user addresses:write',
    'POST account/addresses/{address}/default' => 'user addresses:write',
    'POST account/alerts'               => 'user alerts:write',
    'POST account/conversations'        => 'user conversations:write',
    'POST account/conversations/{id}/block' => 'user conversations:write',
    'POST account/conversations/{id}/messages' => 'user conversations:write',
    'POST account/conversations/{id}/read' => 'user conversations:write',
    'POST account/conversations/{id}/report' => 'user conversations:write',
    'POST account/keys'                 => 'user account:write',
    'POST account/orders'               => 'user orders:write',
    'POST account/orders/{id}/cancel'   => 'user orders:write',
    'POST account/orders/{id}/pay'      => 'user orders:write',
    'POST account/orders/{id}/returns'  => 'user orders:write',
    'POST account/orders/{id}/returns/{n}/withdraw' => 'user orders:write',
    'POST account/password'             => 'user account:write',
    'POST account/sign-out-everywhere'  => 'user account:write',
    'POST account/wishlist/{listing}'   => 'user wishlist:write',
    'POST auth/sign-out'                => 'user -',
    'POST auth/token'                   => 'none -',
    'POST guest/orders'                 => 'none -',
    'POST guest/orders/{id}/cancel'     => 'none -',
    'POST guest/orders/{id}/pay'        => 'none -',
    'POST guest/orders/{id}/returns'    => 'none -',
    'POST guest/orders/{id}/returns/{n}/withdraw' => 'none -',
    'POST listings'                     => 'user listings:write',
    'POST listings/{id}/comments'       => 'user comments:write',
    'POST listings/{id}/photos'         => 'user listings:write',
    'POST listings/{id}/publish'        => 'user listings:write',
    'POST photos'                       => 'user listings:write',
    'POST users'                        => 'none -',
    'PUT account/addresses/{address}'   => 'user addresses:write',
    'PUT account/cart'                  => 'user cart:write',
    'PUT account/push-subscriptions'    => 'user conversations:write',
    'PUT account/wishlist'              => 'user wishlist:write',
], $routeTable);
pin('every admin route needs an admin key and names an admin scope', [
    'DELETE admin/areas/{id}'                     => 'admin admin:taxonomy',
    'DELETE admin/categories/{id}'                => 'admin admin:taxonomy',
    'DELETE admin/cities/{id}'                    => 'admin admin:taxonomy',
    'DELETE admin/comments/{id}'                  => 'admin admin:comments',
    'DELETE admin/currencies/{code}'              => 'admin admin:taxonomy',
    'DELETE admin/custom-fields/{id}'                    => 'admin admin:taxonomy',
    'DELETE admin/keys/{id}'                      => 'admin admin:keys',
    'DELETE admin/listings/{id}'                  => 'admin admin:listings',
    'DELETE admin/regions/{id}'                   => 'admin admin:taxonomy',
    'DELETE admin/users/{id}'                     => 'admin admin:users',
    'DELETE admin/users/{id}/sessions/{session}'  => 'admin admin:users',
    'DELETE admin/webhooks/{webhook}'             => 'admin admin:webhooks',
    'GET admin/areas/{id}'                        => 'admin admin:taxonomy',
    'GET admin/categories'                        => 'admin admin:taxonomy',
    'GET admin/categories/{id}'                   => 'admin admin:taxonomy',
    'GET admin/cities/{id}'                       => 'admin admin:taxonomy',
    'GET admin/comments'                          => 'admin admin:comments',
    'GET admin/comments/{id}'                     => 'admin admin:comments',
    'GET admin/conversations'                     => 'admin admin:conversations',
    'GET admin/conversations/{id}'                => 'admin admin:conversations',
    'GET admin/currencies/{code}'                 => 'admin admin:taxonomy',
    'GET admin/custom-fields/{id}'                       => 'admin admin:taxonomy',
    'GET admin/jobs'                              => 'admin admin:settings',
    'GET admin/keys'                              => 'admin admin:keys',
    'GET admin/keys/{id}'                         => 'admin admin:keys',
    'GET admin/listings'                          => 'admin admin:listings',
    'GET admin/listings/{id}'                     => 'admin admin:listings',
    'GET admin/messages'                          => 'admin admin:conversations',
    'GET admin/messages/{id}'                     => 'admin admin:conversations',
    'GET admin/regions/{id}'                      => 'admin admin:taxonomy',
    'GET admin/settings'                          => 'admin admin:settings',
    'GET admin/users'                             => 'admin admin:users',
    'GET admin/users/{id}'                        => 'admin admin:users',
    'GET admin/users/{id}/sessions'               => 'admin admin:users',
    'GET admin/webhook-events'                    => 'admin admin:webhooks',
    'GET admin/webhooks'                          => 'admin admin:webhooks',
    'GET admin/webhooks/{webhook}'                => 'admin admin:webhooks',
    'GET admin/webhooks/{webhook}/deliveries'     => 'admin admin:webhooks',
    'PATCH admin/areas/{id}'                      => 'admin admin:taxonomy',
    'PATCH admin/categories/{id}'                 => 'admin admin:taxonomy',
    'PATCH admin/cities/{id}'                     => 'admin admin:taxonomy',
    'PATCH admin/comments/{id}'                   => 'admin admin:comments',
    'PATCH admin/currencies/{code}'               => 'admin admin:taxonomy',
    'PATCH admin/custom-fields/{id}'                     => 'admin admin:taxonomy',
    'PATCH admin/listings/{id}'                   => 'admin admin:listings',
    'PATCH admin/regions/{id}'                    => 'admin admin:taxonomy',
    'PATCH admin/settings'                        => 'admin admin:settings',
    'PATCH admin/users/{id}'                      => 'admin admin:users',
    'PATCH admin/webhooks/{webhook}'              => 'admin admin:webhooks',
    'POST admin/areas'                            => 'admin admin:taxonomy',
    'POST admin/categories'                       => 'admin admin:taxonomy',
    'POST admin/cities'                           => 'admin admin:taxonomy',
    'POST admin/conversations/{id}/clear-report'  => 'admin admin:conversations',
    'POST admin/conversations/{id}/close'         => 'admin admin:conversations',
    'POST admin/currencies'                       => 'admin admin:taxonomy',
    'POST admin/custom-fields'                           => 'admin admin:taxonomy',
    'POST admin/keys'                             => 'admin admin:keys',
    'POST admin/keys/{id}/rotate'                 => 'admin admin:keys',
    'POST admin/listings/{id}/bump'               => 'admin admin:listings',
    'POST admin/listings/{id}/publish'            => 'admin admin:listings',
    'POST admin/messages/{id}/release'            => 'admin admin:conversations',
    'POST admin/messages/{id}/remove'             => 'admin admin:conversations',
    'POST admin/regions'                          => 'admin admin:taxonomy',
    'POST admin/users/{id}/sign-out-everywhere'   => 'admin admin:users',
    'POST admin/webhooks'                         => 'admin admin:webhooks',
    'POST admin/webhooks/{webhook}/rotate-secret' => 'admin admin:webhooks',
    'POST admin/webhooks/{webhook}/test'          => 'admin admin:webhooks',
], $adminTable);
$secret = array_keys(array_filter($coreTable->all(), static fn (RouteSpec $r): bool => !$r->replayable()));
sort($secret);
pin('answers holding a secret are never stored for an Idempotency-Key', ['POST account/keys', 'POST account/password', 'POST admin/keys', 'POST admin/keys/{id}/rotate', 'POST admin/webhooks', 'POST admin/webhooks/{webhook}/rotate-secret', 'POST auth/token', 'POST guest/orders', 'POST guest/orders/{id}/cancel', 'POST guest/orders/{id}/pay', 'POST guest/orders/{id}/returns', 'POST guest/orders/{id}/returns/{n}/withdraw'], $secret);
$threwPublic = false;
try {
    new RouteSpec('POST', 'x', RouteSpec::write([RouteSpec::class, 'key'], 'X', 'x', RouteSpec::AUTH_PUBLIC, null));
} catch (\InvalidArgumentException $e) {
    $threwPublic = true;
}
check('a public write is refused', $threwPublic);

harness_section('plugin routes');
$old    = $none + ['deprecated' => '2026-10-04', 'sunset' => '2027-04-01'];
$logged = [];
$built  = api_with_filter('api_routes', static fn (array $routes): array => $routes + [
    'GET ext/acme/offers/{id}' => $none + ['plugin' => 'acme'],
    'GET offers'               => $none,
    'GET ext/Acme/x'           => $none,
    'GET ext/acme/broken'      => ['handler' => 'no_such_function', 'plugin' => 'acme'],
    'GET listings'             => $none,
    'GET runs/{id}'            => $old,
    'GET listings/{id}'        => $old,
], static fn () => Router::build($validator, $core, $log));
pin('an ext/<slug>/ route is added', ['id' => '5'], $built->match('GET', 'ext/acme/offers/5')->args());
pin('a path outside ext/ is dropped', null, $built->match('GET', 'offers'));
pin('a slug in capitals is dropped', null, $built->match('GET', 'ext/Acme/x'));
pin('a deprecated route with a sunset is dropped outside ext/ too', null, $built->match('GET', 'runs/7'));
check('each refusal is logged once, naming the rule', count($logged) === 6 && str_contains($logged[0], 'ext/<plugin-slug>/'));
check('a core route cannot be replaced', $built->match('GET', 'listings') !== null
    && (bool) array_filter($logged, static fn (string $m): bool => str_contains($m, 'GET listings refused: plugin paths')));
$router2 = new Router($validator, ['GET ext/core/thing' => $none], $log);
$logged  = [];
check('a plugin cannot replace even an ext/ core route', !$router2->addPlugin('GET', 'ext/core/thing', ['plugin' => 'core'] + $none) && str_contains($logged[0], 'replace a core route'));

osc_api_register_route('GET', '/ext/acme/hello/', $none + ['plugin' => 'acme']);
$logged = [];
$built  = Router::build($validator, $core, $log);
pin('osc_api_register_route() adds through the api_routes filter', 'GET ext/acme/hello', $built->match('GET', 'ext/acme/hello')->route()->key());
$saved = Plugins::detach('api_routes');
$tmp   = sys_get_temp_dir() . '/osc-route-owner-' . getmypid();
@mkdir($tmp . '/elsewhere/real-name', 0777, true);
@mkdir($tmp . '/plugins', 0777, true);
@mkdir($tmp . '/content', 0777, true);
file_put_contents($tmp . '/elsewhere/real-name/index.php', "<?php osc_api_register_route('GET', 'ext/linkname/x', ['handler' => 'strlen', 'auth' => 'none']);");
file_put_contents($tmp . '/content/stray.php', "<?php osc_api_register_route('GET', 'ext/stray/x', ['handler' => 'strlen', 'auth' => 'none']);");
symlink($tmp . '/elsewhere/real-name', $tmp . '/plugins/linkname');
Plugins::includeAs('plugin', 'linkname', $tmp . '/plugins/linkname/index.php');
Plugins::runAs('theme', 'acmetheme', static fn () => osc_api_register_route('GET', 'ext/acmetheme/x', $none));
include $tmp . '/content/stray.php';
osc_api_register_route('GET', 'ext/coreside/x', $none);
$tagged = osc_apply_filter('api_routes', []);
exec('rm -rf ' . escapeshellarg($tmp));
pin('a symlinked plugin\'s route is tagged with the folder core loaded it by', 'linkname', $tagged['GET ext/linkname/x']['plugin'] ?? null);
pin('a theme\'s route is tagged with the theme', 'acmetheme', $tagged['GET ext/acmetheme/x']['plugin'] ?? null);
pin('a file core did not load as a plugin tags nothing', false, isset($tagged['GET ext/stray/x']['plugin']));
pin('a core caller tags nothing', false, isset($tagged['GET ext/coreside/x']['plugin']));
$logged = [];
pin('...so its ext/ route is refused', null, Router::build($validator, $core, $log)->match('GET', 'ext/coreside/x'));
check('a tagged route is served', Router::build($validator, $core, $log)->match('GET', 'ext/linkname/x') !== null);
Plugins::detach('api_routes');
foreach ($saved as $priority => $callbacks) {
    foreach ($callbacks as $callback) {
        Plugins::addHook('api_routes', $callback, $priority);
    }
}
$built = api_with_filter('api_routes', static function (array $routes): array {
    unset($routes['GET ext/acme/hello']);

    return $routes;
}, static fn () => Router::build($validator, $core, $log));
pin('a later filter can remove a plugin route', null, $built->match('GET', 'ext/acme/hello'));
check('Router keeps no static registry', (new ReflectionClass(Router::class))->getStaticProperties() === []);

harness_section('Kernel dispatch');
$store = new class () implements CredentialStore {
    public function findByTokenId(string $tokenId): ?StoredKey
    {
    return null;
    }
    public function find(int $id): ?StoredKey
    {
    return null;
    }
    public function insert(StoredKey $key): int
    {
    return 1;
    }
    public function touch(int $id, string $ip, int $time): void
    {
    }
    public function revoke(int $id): bool
    {
    return false;
    }
};
$kernel = static function (ApiSettings $settings) use ($validator, $core, $store): Kernel {
    return api_test_kernel(new Router($validator, $core), api_test_authenticator(new ApiKeys($store, new Scopes(), new SystemClock())), $settings, validator: $validator);
};
$on   = $kernel(new ApiSettings(true));
$call = static fn (string $method, ?string $path, ?Kernel $k = null): Response => ($k ?? $on)->handle(new Request($method, $path, [], [], '127.0.0.1'));

$r = $call('GET', 'v1/nothing');
pin('an unknown endpoint is 404 problem+json', [404, 'not_found', Response::PROBLEM_TYPE], [$r->status(), $r->body()['code'], $r->prepare('GET')['headers']['Content-Type']]);
pin('the problem names the request as instance', 'urn:request:' . $r->header('Request-Id'), $r->body()['instance']);
pin('an unknown version is 404', [404, 'urn:request:'], [$call('GET', 'v9/listings')->status(), substr($call('GET', 'v9/listings')->body()['instance'], 0, 12)]);
pin('no version at all is 404', 404, $call('GET', '')->status());
pin('a refused path is 404', [404, 'urn:request:'], [$call('GET', null)->status(), substr($call('GET', null)->body()['instance'], 0, 12)]);
$r = $call('POST', 'v1/listings/4');
pin('a known path with another method is 405 with Allow', [405, 'GET, DELETE, HEAD'], [$r->status(), $r->header('Allow')]);
$r = $call('GET', 'v1/listings/4');
pin('a match runs the handler with its args', [200, ['args' => ['id' => '4']]], [$r->status(), $r->body()['data']]);
pin('the version root runs', 200, $call('GET', 'v1')->status());
$off = $kernel(new ApiSettings(false));
$docSpec = ['handler' => $handler] + Router::core()['GET openapi.json'];
$docs    = static fn (ApiSettings $settings): int => api_test_kernel(new Router($validator, ['GET openapi.json' => $docSpec]), api_test_authenticator(new ApiKeys($store, new Scopes(), new SystemClock())), $settings, validator: $validator)
    ->handle(new Request('GET', 'v1/openapi.json', [], [], '127.0.0.1'))->status();
pin('the OpenAPI document needs no credential', 200, $docs(new ApiSettings(true)));
pin('a switched-off API answers 403 api_disabled', [403, 'api_disabled'], [$call('GET', 'v1/listings', $off)->status(), $call('GET', 'v1/listings', $off)->body()['code']]);

harness_section('core refusals');
$refusing = static fn (\Throwable $e): array => ['handler' => static function () use ($e): Response {
    throw $e;
}, 'auth' => RouteSpec::AUTH_NONE];
$refusals = api_test_kernel(new Router($validator, [
    'GET r/missing'   => $refusing(new \mindstellar\exception\NotFoundException('No such thing.')),
    'GET r/conflict'  => $refusing(new \mindstellar\exception\ConflictException('Already done.')),
    'GET r/forbidden' => $refusing(new \mindstellar\exception\ForbiddenException('Not on this site.')),
    'GET r/blocked'   => $refusing(new \mindstellar\exception\BlockedException('Wait.', 30)),
    'GET r/invalid'   => $refusing(\mindstellar\exception\InvalidException::all([
        ['pointer' => '/a', 'code' => 'invalid', 'message' => 'is bad'],
        ['pointer' => '/b', 'code' => 'taken', 'message' => 'is worse'],
    ])),
    'GET r/refused'   => $refusing(new \mindstellar\exception\RefusedException('Not now.')),
    'GET r/conversation' => $refusing(new \mindstellar\exception\ForbiddenException('This conversation is blocked', \mindstellar\messaging\MessagePolicy::BLOCKED)),
]), api_test_authenticator(new ApiKeys($store, new Scopes(), new SystemClock())), new ApiSettings(true), validator: $validator);
$refused = static fn (string $path): Response => $refusals->handle(new Request('GET', 'v1/r/' . $path, [], [], '127.0.0.1'));
pin('NotFound is 404, Conflict 409, Forbidden 403', [[404, 'not_found'], [409, 'conflict'], [403, 'forbidden']], [
    [$refused('missing')->status(), $refused('missing')->body()['code']],
    [$refused('conflict')->status(), $refused('conflict')->body()['code']],
    [$refused('forbidden')->status(), $refused('forbidden')->body()['code']],
]);
pin('Blocked is 429 login_blocked with Retry-After', [429, 'login_blocked', '30'], [$refused('blocked')->status(), $refused('blocked')->body()['code'], $refused('blocked')->header('Retry-After')]);
pin('Invalid is 422 with every field', [422, ['/a', '/b']], [$refused('invalid')->status(), array_column($refused('invalid')->body()['errors'], 'pointer')]);
pin('a blocked conversation is 403 forbidden titled for messaging', [403, 'forbidden', 'This conversation is blocked, so no message can be sent.', 'This conversation is blocked'], [$refused('conversation')->status(), $refused('conversation')->body()['code'], $refused('conversation')->body()['title'], $refused('conversation')->body()['detail']]);
pin('any other refusal is 422 with its message', [422, 'Not now.'], [$refused('refused')->status(), $refused('refused')->body()['detail']]);

harness_section('composition root');
$services = new ApiServices(
    new ApiSettings(true),
    new Scopes(),
    new ApiCredential(),
    api_test_users(),
    new SystemClock(),
    api_test_limiter()
);
check('each service is built once and shared', $services->access()->keys() === $services->access()->keys()
    && $services->authenticator() === $services->authenticator()
    && $services->access()->keyService() === $services->access()->keyService());
check('one clock for every service', $services->clock() === $services->clock());
pin('a class that is not a core controller is refused', 'LogicException', (static function () use ($services): string {
    try {
        ($services->handlers())(InstanceController::class);
    } catch (\LogicException $e) {
        return 'LogicException';
    }

    return 'built';
})());
$table   = Router::core();
$classes = [];
foreach ($table as $spec) {
    if (is_array($spec['handler']) && is_string($spec['handler'][0])) {
        $classes[$spec['handler'][0]] = true;
    }
}
$unbuilt = [];
foreach (array_keys($classes) as $class) {
    try {
        ($services->handlers())($class);
    } catch (\LogicException $e) {
        $unbuilt[] = $class;
    } catch (\Throwable $e) {
        // Built far enough to need the database: it is a core controller.
    }
}
pin('every core route\'s controller is built from the services', [], $unbuilt);
check('a controller is built once per request', ($services->handlers())(\mindstellar\api\controller\AuthController::class) === ($services->handlers())(\mindstellar\api\controller\AuthController::class));

harness_section('ApiCall');
$apiCall = new ApiCall(new Request('GET', 'v1/x'), Credential::anonymous(), ['id' => '12', 'photo' => '-3', 'slug' => 'cars']);
pin('intArg: digits as an int, anything else 0', [12, 0, 0, 0], [$apiCall->intArg(), $apiCall->intArg('photo'), $apiCall->intArg('slug'), $apiCall->intArg('missing')]);
pin('arg: the value, or null', ['cars', null], [$apiCall->arg('slug'), $apiCall->arg('missing')]);

harness_section('versions');
pin('a core route serves every live version by default', ['v1'], (new RouteSpec('GET', 'x', $none))->versions());
pin('with a v2 live too, it serves both', ['v1', 'v2'], (new RouteSpec('GET', 'x', $none, live: ['v1', 'v2']))->versions());
$v2Handler = static fn (ApiCall $call): Response => Response::ok(['v2' => true]);
$v2        = new Router($validator, $core + ['v2 GET listings' => ['handler' => $v2Handler, 'auth' => RouteSpec::AUTH_NONE]], $log, versions: ['v1', 'v2']);
pin('an unchanged core route answers in v1 and v2', ['GET listings/{id}', 'GET listings/{id}'], [$v2->match('GET', 'listings/3', 'v1')?->route()->key(), $v2->match('GET', 'listings/3', 'v2')?->route()->key()]);
check('a route that names v2 replaces the shared one in v2 only', $v2->match('GET', 'listings', 'v2')?->route()->handler() === $v2Handler
    && $v2->match('GET', 'listings', 'v1')?->route()->handler() === $handler);
check('a plugin route that names no version stays on v1', $v2->addPlugin('GET', 'ext/pinned/x', ['plugin' => 'pinned'] + $none)
    && $v2->match('GET', 'ext/pinned/x', 'v1') !== null && $v2->match('GET', 'ext/pinned/x', 'v2') === null);
check('a plugin route may opt in to v2', $v2->addPlugin('GET', 'ext/pinned/both', ['plugin' => 'pinned'] + $none + ['versions' => ['v1', 'v2']])
    && $v2->match('GET', 'ext/pinned/both', 'v2') !== null);
pin('a context built without a request, as a webhook payload is, keeps the pinned version', 'v1', (new \mindstellar\api\serializer\ViewContext(Credential::anonymous(), 'en_US'))->version());
pin('osc_api_url() points at the pinned version unless told otherwise', ['http://localhost/api/v1/ext/a', 'http://localhost/api/v2'], [osc_api_url('ext/a'), osc_api_url('', 'v2')]);
osc_set_preference('rewriteEnabled', '0');
pin('without friendly URLs a page number goes before page=api, which routes the call', 'http://localhost/index.php?path=v1/listings&page=2&page=api', osc_api_url('listings?page=2'));
pin('without friendly URLs and no page number the URL is unchanged', 'http://localhost/index.php?page=api&path=v1/listings&limit=2', osc_api_url('listings?limit=2'));
osc_set_preference('rewriteEnabled', '1');
pin('an unknown version is refused', 'GET x: unknown API version v9.', (static function () use ($none): string {
    try {
        new RouteSpec('GET', 'x', $none + ['versions' => ['v9']]);
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return 'accepted';
})());
$v2Kernel = api_test_kernel(new Router($validator, ['v2 GET hello' => $none], $log, versions: ['v1', 'v2']), api_test_authenticator(new ApiKeys($store, new Scopes(), new SystemClock())), new ApiSettings(true), validator: $validator);
pin('the kernel answers the versions its router serves', [200, 404], [
    $v2Kernel->handle(new Request('GET', 'v2/hello', [], [], '127.0.0.1'))->status(),
    $v2Kernel->handle(new Request('GET', 'v3/hello', [], [], '127.0.0.1'))->status(),
]);
$versioned = new Router($validator, ['v1 GET only-v1' => $none]);
pin('a table key may name its version', [['v1'], null], [$versioned->match('GET', 'only-v1')?->route()->versions(), $versioned->match('GET', 'only-v1', 'v9')]);

harness_section('plugin route rules');
$photo = new RouteSpec('GET', 'x/{photo}', $none);
$named = new RouteSpec('GET', 'x/{name}', $none + ['where' => ['name' => '[a-z]+']]);
check('{photo} is digits when overlaps are checked, as when matching', !$photo->overlaps($named) && !$named->overlaps($photo));
$whereRefusal = static function (string $pattern) use ($none): string {
    try {
        new RouteSpec('GET', 'ext/acme/cars/{kind}/{id}', $none + ['where' => ['kind' => $pattern]]);
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return '';
};
pin('a where pattern with a capturing group is refused', 'GET ext/acme/cars/{kind}/{id}: where: kind has a capturing group; use (?:...).', $whereRefusal('(new|used)'));
check('a named group is refused too', str_contains($whereRefusal('(?<k>new)'), 'capturing group'));
check('a pattern that breaks out of its group is refused', str_contains($whereRefusal('x)|(.*'), 'not a valid pattern') && str_contains($whereRefusal('x)|(?:.*'), 'not a valid pattern'));
check('a pattern that matches a / is refused', str_contains($whereRefusal('.+'), 'matches a /') && str_contains($whereRefusal('[a-z/]+'), 'matches a /'));
check('a verb, a bad regex and an empty pattern are refused', str_contains($whereRefusal('a(*ACCEPT)'), 'not a valid pattern')
    && str_contains($whereRefusal('[a-'), 'not a valid pattern') && str_contains($whereRefusal(''), 'not a valid pattern'));
$kinds = new RouteSpec('GET', 'ext/acme/cars/{kind}/{id}', $none + ['where' => ['kind' => '(?:new|used)']]);
pin('a normal pattern still works, and {id} keeps its own capture', [['kind' => 'new', 'id' => '7'], null, null, null], [
    $kinds->match('ext/acme/cars/new/7'), $kinds->match('ext/acme/cars/old/7'), $kinds->match('ext/acme/cars/new/x'), $kinds->match('ext/acme/cars/new/used/7'),
]);
$logged = [];
check('a bad where pattern drops the plugin route and logs why', !(new Router($validator, $core, $log))->addPlugin('GET', 'ext/acme/x/{a}', ['plugin' => 'acme'] + $none + ['where' => ['a' => '(a)']])
    && str_contains($logged[0] ?? '', 'capturing group'));
$extValidator = new Validator(['Thing' => ['type' => 'object'], 'Problem' => ['type' => 'object'], 'ExtAcmeThing' => ['type' => 'object']]);
$logged       = [];
$extScopes    = new Scopes([
    'ext:acme:read' => ['description' => 'Read', 'audience' => Scopes::AUDIENCE_MODERATOR], 'ext:acme:write' => 'Write',
    'ext:acme:mine' => ['description' => 'Own', 'audience' => Scopes::AUDIENCE_USER], 'ext:other:write' => 'Other',
]);
$rules        = new Router($extValidator, $core, $log, scopes: $extScopes);
check('a core-only key is refused on a plugin route', !$rules->addPlugin('POST', 'ext/acme/up', ['plugin' => 'acme'] + ['handler' => $handler, 'upload' => true])
    && str_contains($logged[0] ?? '', 'only core routes may set upload'));
$logged = [];
check('a $ref to a core component is refused', !$rules->addPlugin('GET', 'ext/acme/thing', ['plugin' => 'acme'] + $none + ['responses' => [200 => ['$ref' => '#/components/schemas/Thing']]])
    && str_contains($logged[0] ?? '', 'core component Thing'));
check('its own Ext component and Problem are allowed', $rules->addPlugin('GET', 'ext/acme/own', ['plugin' => 'acme'] + $none + ['responses' => [
    200 => ['$ref' => '#/components/schemas/ExtAcmeThing'], 404 => ['$ref' => '#/components/schemas/Problem'],
]]));
$logged = [];
check('ext/<slug>/ takes a route from the plugin named <slug>', $rules->addPlugin('GET', 'ext/acme/a', $none + ['plugin' => 'acme']) && $logged === []);
check('ext/<slug>/ refuses and logs a route from another plugin', !$rules->addPlugin('GET', 'ext/acme/b', $none + ['plugin' => 'evil'])
    && str_contains($logged[0] ?? '', 'GET ext/acme/b (plugin evil) refused: ext/acme/ belongs to plugin acme'));
$logged = [];
check('ext/<slug>/ refuses and logs a route that names no plugin', !$rules->addPlugin('GET', 'ext/acme/c', $none)
    && str_contains($logged[0] ?? '', 'GET ext/acme/c refused: ext/acme/ belongs to plugin acme'));
$logged = [];
$rules->addPlugin('GET', 'ext/acme/{any}', $none + ['plugin' => 'acme']);
$rules->addPlugin('GET', 'ext/acme/fixed', $none + ['plugin' => 'acme']);
check('an overlap is logged and the first route answers', str_contains(implode("\n", $logged), 'GET ext/acme/fixed (plugin acme) overlaps GET ext/acme/{any}')
    && $rules->match('GET', 'ext/acme/fixed')?->route()->key() === 'GET ext/acme/{any}');
$logged = [];
check('the same method and path twice is refused', !$rules->addPlugin('GET', 'ext/acme/a', $none + ['plugin' => 'acme'])
    && str_contains($logged[0] ?? '', 'same method and path'));
$logged = [];
check('a plugin route with user or admin auth and no scope is refused, a read too', !$rules->addPlugin('POST', 'ext/acme/w1', ['plugin' => 'acme'] + ['handler' => $handler])
    && !$rules->addPlugin('PATCH', 'ext/acme/w2', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_USER])
    && !$rules->addPlugin('GET', 'ext/acme/r0', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_USER])
    && !$rules->addPlugin('GET', 'ext/acme/r00', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_ADMIN])
    && count($logged) === 4 && str_contains($logged[2], 'must name a scope'));
$logged = [];
check('an admin route naming a non-admin scope is refused, so a key holding only listings:read cannot run as an admin', !$rules->addPlugin('GET', 'ext/acme/a1', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_ADMIN, 'scope' => 'listings:read'])
    && !$rules->addPlugin('POST', 'ext/acme/a2', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'account:write'])
    && count($logged) === 2 && str_contains($logged[0], 'admin: or ext: scope'));
check('an admin route naming an admin: or ext: scope is kept', $rules->addPlugin('GET', 'ext/acme/a3', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_ADMIN, 'scope' => 'admin:listings'])
    && $rules->addPlugin('GET', 'ext/acme/a4', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_ADMIN, 'scope' => 'ext:acme:read']));
$logged = [];
check('an admin route naming another plugin\'s, an undeclared or a user-audience ext: scope is refused', !$rules->addPlugin('POST', 'ext/acme/x1', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:other:write'])
    && !$rules->addPlugin('POST', 'ext/acme/x2', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:acme:nope'])
    && !$rules->addPlugin('POST', 'ext/acme/x3', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:acme:mine'])
    && !$rules->addPlugin('POST', 'ext/acme/x4', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:acmex:write'])
    && count($logged) === 4 && str_contains($logged[0], 'only name its own plugin') && str_contains($logged[1], 'not declared')
    && str_contains($logged[2], 'admin or moderator audience') && str_contains($logged[3], 'only name its own plugin'));
check('a user route may still name a user-audience ext: scope', $rules->addPlugin('GET', 'ext/acme/x5', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_USER, 'scope' => 'ext:acme:mine']));
osc_add_filter('api_scopes', static fn (array $s): array => $s + ['ext:hooked:run' => 'Run']);
check('with no Scopes given, the api_scopes hook decides', (new Router($extValidator, [], $log))->addPlugin('POST', 'ext/hooked/run', ['plugin' => 'hooked'] + ['handler' => $handler, 'scope' => 'ext:hooked:run'])
    && !(new Router($extValidator, [], $log))->addPlugin('POST', 'ext/hooked/run', ['plugin' => 'hooked'] + ['handler' => $handler, 'scope' => 'ext:hooked:other']));
check('a plugin route may opt out of Idempotency-Key replay', $rules->addPlugin('POST', 'ext/acme/secret', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:acme:write', 'replayable' => false])
    && !$rules->match('POST', 'ext/acme/secret')->route()->replayable());
check('with a scope, or with auth none or public, it is kept', $rules->addPlugin('POST', 'ext/acme/w3', ['plugin' => 'acme'] + ['handler' => $handler, 'scope' => 'ext:acme:write'])
    && $rules->addPlugin('POST', 'ext/acme/w4', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_NONE])
    && $rules->addPlugin('GET', 'ext/acme/r1', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_USER, 'scope' => 'ext:acme:read'])
    && $rules->addPlugin('GET', 'ext/acme/r2', ['plugin' => 'acme'] + ['handler' => $handler]));
$logged = [];
check('an unknown spec key is refused, so a typo cannot drop a rule', !$rules->addPlugin('GET', 'ext/acme/typo', ['plugin' => 'acme'] + ['handler' => $handler, 'auth' => RouteSpec::AUTH_USER, 'scopes' => 'ext:acme:read'])
    && str_contains($logged[0] ?? '', 'unknown spec key scopes'));
$logged = [];
check('Listing, ListingPage, Photo, PageMeta and PageLinks may be $ref-ed', (new Router(new Validator(['Listing' => [], 'ListingPage' => [], 'Photo' => [], 'PageMeta' => [], 'PageLinks' => []]), [], $log))->addPlugin('GET', 'ext/acme/page', ['plugin' => 'acme'] + $none + ['responses' => [
    200 => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Listing']], 'meta' => ['$ref' => '#/components/schemas/PageMeta'], 'links' => ['$ref' => '#/components/schemas/PageLinks']]],
    201 => ['$ref' => '#/components/schemas/ListingPage'], 202 => ['$ref' => '#/components/schemas/Photo'],
]]), implode("\n", $logged));
osc_api_register_route('GET', 'ext/dup/x', $none + ['summary' => 'first', 'plugin' => 'dup']);
osc_api_register_route('GET', 'ext/dup/x', $none + ['summary' => 'second', 'plugin' => 'dup']);
pin('osc_api_register_route() keeps the first of two registrations', 'first', Router::build($validator, $core, $log)->match('GET', 'ext/dup/x')?->route()->summary());

harness_section('prepare and kit');
$prepCore = ['POST prep' => [
    'handler' => static fn (ApiCall $c): Response => Response::ok(['prepared' => $c->prepared()]),
    'auth'    => RouteSpec::AUTH_NONE,
    'prepare' => static fn (ApiCall $c): string => 'staged for ' . $c->request()->method(),
]];
$prepKernel = api_test_kernel(new Router($validator, $prepCore), api_test_authenticator(new ApiKeys($store, new Scopes(), new SystemClock())), new ApiSettings(true), validator: $validator);
pin('a prepare step runs first and the handler reads its result', 'staged for POST', $prepKernel->handle(new Request('POST', 'v1/prep', [], [], '127.0.0.1'))->body()['data']['prepared'] ?? null);
pin('a call built without services has no kit', 'LogicException', (static function (): string {
    try {
        (new ApiCall(new Request('GET', 'v1/x'), Credential::anonymous()))->kit();
    } catch (\LogicException $e) {
        return 'LogicException';
    }

    return 'kit';
})());
$kitRouter = new Router($validator, ['GET k' => ['handler' => static fn (ApiCall $c): Response => Response::ok(['kit' => get_class($c->kit())]), 'auth' => RouteSpec::AUTH_NONE]], kit: static fn (): \mindstellar\api\ApiKit => new \mindstellar\api\ApiKit($services));
pin('a route built with a kit hands it to the call', \mindstellar\api\ApiKit::class, $kitRouter->match('GET', 'k')->route()->call(new Request('GET', 'v1/k'), Credential::anonymous(), [])->body()['data']['kit']);

harness_section('cache headers');
$policy = new CachePolicy(60);
$keyed  = new Credential(\mindstellar\apikey\CredentialKind::KEY, ['listings:read'], 4);
$cc     = static fn (string $path): string => $policy->header(new Request('GET', 'v1/' . $path), $keyed);
pin('account, admin and session reads are never stored', ['private, no-store', 'private, no-store', 'private, no-store', 'private, no-store'], [
    $cc('account'), $cc('account/keys/3'), $cc('admin/listings'), $cc('admin/users/4/sessions'),
]);
$readVary = static fn (CachePolicy $p, array $query): array => $p->vary(new Request('GET', 'v1/regions/1/cities', $query), false);
pin('a site with one language does not vary on Accept-Language', ['Authorization', 'X-Shopclass-Token'], $readVary($policy, []));
$many = new CachePolicy(60, true);
pin('with several, a read without locale varies on Accept-Language', ['Authorization', 'X-Shopclass-Token', 'Accept-Language'], $readVary($many, []));
pin('a read with locale does not', ['Authorization', 'X-Shopclass-Token'], $readVary($many, ['locale' => 'en_US']));
pin('other keyed reads are revalidated', ['private, no-cache', 'private, no-cache'], [$cc('listings/4'), $cc('accounts-like')]);

harness_section('plugin schemas');
$schemaLog = [];
$checked   = \mindstellar\api\schema\ExtensionSchemas::check([
    'ExtAcmeRating' => ['type' => 'object', 'properties' => ['by' => ['$ref' => '#/components/schemas/ExtAcmeUser'], 'err' => ['$ref' => '#/components/schemas/Problem']]],
    'ExtAcmeUser'   => ['type' => 'object'],
    'ExtAcmeLeak'   => ['$ref' => '#/components/schemas/User'],
    'Listing'       => ['type' => 'object'],
], static function (string $m) use (&$schemaLog): void {
    $schemaLog[] = $m;
});
pin('Ext components that refer to each other and to Problem are kept', ['ExtAcmeRating', 'ExtAcmeUser'], array_keys($checked));
check('a core name, or a $ref to a core component, is refused', count($schemaLog) === 2 && str_contains(implode("\n", $schemaLog), 'core component User'));
pin('osc_api_register_schema() names the component and returns its $ref', ['$ref' => '#/components/schemas/ExtAcmeRatingsRating'], osc_api_register_schema('acme-ratings', 'Rating', ['type' => 'object']));

harness_section('problems');
pin('a plugin code from api_problem_codes', [409, 'ext_acme_taken', 'Already taken.'], api_with_filter(
    'api_problem_codes',
    static fn (array $codes): array => $codes + ['ext_acme_taken' => [409, 'Already taken.']],
    static fn (): array => [\mindstellar\api\Problem::make('ext_acme_taken')->status(), \mindstellar\api\Problem::make('ext_acme_taken')->body()['code'], \mindstellar\api\Problem::make('ext_acme_taken')->body()['title']]
));
pin('an unknown code is a 500', [500, 'server_error'], [\mindstellar\api\Problem::make('ext_acme_nope')->status(), \mindstellar\api\Problem::make('ext_acme_nope')->body()['code']]);
pin('a field error is about the body unless it says otherwise', ['body', 'query'], [
    \mindstellar\api\ProblemException::field('/a', 'invalid', 'bad')->response()->body()['errors'][0]['in'],
    \mindstellar\api\ProblemException::field('/a', 'invalid', 'bad', 'query')->response()->body()['errors'][0]['in'],
]);
pin('refused and rejected errors are about the body', ['body', 'body'], [
    \mindstellar\api\Problem::refused([['pointer' => '/a', 'code' => 'invalid', 'message' => 'bad']])->body()['errors'][0]['in'],
    \mindstellar\api\Problem::rejected('No.')->body()['errors'][0]['in'],
]);
pin('a core refusal reason maps to its API code', ['feature_disabled', 'wrong_credential', 'forbidden'], [
    \mindstellar\api\Problem::fromRefusal(new \mindstellar\exception\ForbiddenException('Off.', \mindstellar\exception\ForbiddenException::DISABLED))->body()['code'],
    \mindstellar\api\Problem::fromRefusal(new \mindstellar\exception\ForbiddenException('Sign in.', \mindstellar\exception\ForbiddenException::SIGN_IN))->body()['code'],
    \mindstellar\api\Problem::fromRefusal(new \mindstellar\exception\ForbiddenException('No.', 'something_else'))->body()['code'],
]);

foreach ([
    new \mindstellar\exception\RefusedException('No.'),
    new \mindstellar\exception\ForbiddenException('No.', \mindstellar\exception\ForbiddenException::SIGN_IN),
    new \mindstellar\exception\NotFoundException('No.'),
    new \mindstellar\exception\ConflictException('No.', \mindstellar\exception\ConflictException::ALREADY_REVIEWED),
    new \mindstellar\exception\InvalidException('/body', 'minLength', 'No.'),
    \mindstellar\exception\BlockedException::rateLimit('No.', 5),
    new \mindstellar\exception\BlockedException('No.', 5),
] as $refused) {
    pin(get_class($refused) . ' answers the status the web pages use', $refused->httpStatus(), \mindstellar\api\Problem::fromRefusal($refused)->status());
}

harness_section('If-Match');
$coreGets  = [];
$unchecked = [];
foreach (array_keys(Router::core()) as $key) {
    [$method, $path] = explode(' ', (string) preg_replace('/^v\d+ /', '', $key), 2);
    $coreGets[$path] = ($coreGets[$path] ?? false) || $method === 'GET';
}
foreach (array_keys(Router::core()) as $key) {
    [$method, $path] = explode(' ', (string) preg_replace('/^v\d+ /', '', $key), 2);
    if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true) && ($coreGets[$path] ?? false) && !(new \mindstellar\api\http\RowVersions())->supports($path)) {
        $unchecked[] = $key;
    }
}
pin('every core write with If-Match checks a stored version under a row lock', [], $unchecked);

exit(harness_result());

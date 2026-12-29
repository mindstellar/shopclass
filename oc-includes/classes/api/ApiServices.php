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

use mindstellar\api\auth\AccessTokens;
use mindstellar\api\auth\Authenticator;
use mindstellar\api\auth\FailureCounter;
use mindstellar\api\auth\MemoisedRows;
use mindstellar\api\auth\PageTokenAuth;
use mindstellar\api\auth\RefreshRetries;
use mindstellar\api\auth\RefreshTokens;
use mindstellar\api\auth\SignInTokens;
use mindstellar\api\auth\TokenIssuer;
use mindstellar\api\auth\UserRows;
use mindstellar\api\http\CachePolicy;
use mindstellar\api\http\SiteOrigin;
use mindstellar\api\idempotency\Idempotency;
use mindstellar\api\idempotency\KvIdempotencyStore;
use mindstellar\api\identity\AdminSession;
use mindstellar\api\ratelimit\RateLimiter;
use mindstellar\api\ratelimit\RatePolicy;
use mindstellar\api\read\CategoryCatalog;
use mindstellar\api\read\Cursor;
use mindstellar\api\read\ListingReader;
use mindstellar\api\read\ListingSearch;
use mindstellar\api\read\SiteFacts;
use mindstellar\api\routing\Router;
use mindstellar\api\schema\Definitions;
use mindstellar\api\schema\ExtensionSchemas;
use mindstellar\api\schema\OpenApi;
use mindstellar\api\schema\Schema;
use mindstellar\api\schema\Validator;
use mindstellar\api\serializer\CustomFieldSerializer;
use mindstellar\api\serializer\EventData;
use mindstellar\api\serializer\ExtensionMembers;
use mindstellar\api\serializer\Extensions;
use mindstellar\api\serializer\Links;
use mindstellar\api\serializer\ListingSerializer;
use mindstellar\api\serializer\PageSerializer;
use mindstellar\api\serializer\SiteLinks;
use mindstellar\api\serializer\SparseFieldset;
use mindstellar\api\serializer\UserSerializer;
use mindstellar\api\serializer\ViewContext;
use mindstellar\api\write\CustomFieldValues;
use mindstellar\api\write\ImageFetcher;
use mindstellar\api\write\ListingWriter;
use mindstellar\api\write\OwnedListings;
use mindstellar\api\write\PhotoIntake;
use mindstellar\api\write\PhotoStage;
use mindstellar\apikey\ApiAccess;
use mindstellar\apikey\ApiSettings;
use mindstellar\apikey\Credential;
use mindstellar\apikey\PageTokens;
use mindstellar\apikey\Scopes;
use mindstellar\apikey\SignInStore;
use mindstellar\auth\AdminStore;
use mindstellar\auth\AuthStamp;
use mindstellar\comment\CommentQuery;
use mindstellar\container\Container;
use mindstellar\currency\CurrencyService;
use mindstellar\database\Db;
use mindstellar\fields\FieldService;
use mindstellar\listing\ListingQuery;
use mindstellar\listing\ListingService;
use mindstellar\listing\PhotoRoom;
use mindstellar\location\LocationQuery;
use mindstellar\messaging\ConversationStore;
use mindstellar\moderation\ListingModeration;
use mindstellar\pages\PageQuery;
use mindstellar\user\AccountService;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\UserRoles;
use mindstellar\user\UserQuery;
use mindstellar\utility\Clock;
use mindstellar\webhook\WebhookServices;

/**
 * The API's composition root: every service is built here on first use and shared after.
 * site() is the one for this request; tests build their own over test doubles. A core
 * service or query that two API classes use comes from here; one used by a single class is
 * built once in that class's constructor.
 */
final class ApiServices
{
    /** @var array<string,object> service name => instance */
    private array $built = [];

    private ?ApiAccess $access = null;

    /**
     * @param SiteFacts|null    $facts         the site's preferences when null
     * @param Links|null        $links         the site's URLs when null
     * @param PhotoStage|null   $photoStage    the site's temp folder when null
     * @param ImageFetcher|null $fetcher       the cURL downloader when null
     * @param int|null          $maxPhotoBytes the site's photo size cap when null
     */
    public function __construct(
        private ApiSettings $settings,
        private Scopes $scopes,
        private SignInStore $store,
        private UserRows $users,
        private Clock $clock,
        private RateLimiter $limiter,
        private ?SiteFacts $facts = null,
        private ?Links $links = null,
        private ?PhotoStage $photoStage = null,
        private ?ImageFetcher $fetcher = null,
        private ?int $maxPhotoBytes = null
    ) {
    }

    /**
     * The services of this site, shared through the site-wide container. Registered here because
     * core, which fills the container, never names an API class.
     */
    public static function site(): self
    {
        $c = Container::root();
        if (!$c->has(self::class)) {
            $c->set(self::class, static fn (): self => self::fromSite());
        }

        return $c->get(self::class);
    }

    private static function fromSite(): self
    {
        $access       = ApiAccess::site();
        $site         = new self(
            $access->settings(),
            $access->scopes(),
            $access->store(),
            new UserRows(),
            $access->clock(),
            RateLimiter::fromSite($access->clock())
        );
        $site->access = $access;

        return $site;
    }

    /**
     * Keys, sign-ins and page tokens, on this kit's store, scopes and clock.
     */
    public function access(): ApiAccess
    {
        return $this->access ??= new ApiAccess($this->settings, $this->scopes, $this->store, $this->clock);
    }

    public function settings(): ApiSettings
    {
        return $this->settings;
    }

    public function store(): SignInStore
    {
        return $this->store;
    }

    public function users(): UserRows
    {
        return $this->users;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function limiter(): RateLimiter
    {
        return $this->limiter;
    }

    public function kernel(): Kernel
    {
        return $this->once(__FUNCTION__, fn (): Kernel => new Kernel(
            $this->router(),
            $this->authenticator(),
            $this->limiter,
            $this->validator(),
            $this->settings,
            $this->users,
            $this->admins(),
            new Idempotency(new KvIdempotencyStore(), $this->clock),
            ratePolicy: $this->ratePolicy(),
            cachePolicy: new CachePolicy($this->settings->cacheMaxAge(), count($this->facts()->locales()) > 1)
        ));
    }

    /**
     * Core routes and the plugins' routes.
     */
    private function router(): Router
    {
        return $this->once(__FUNCTION__, fn (): Router => Router::build(
            $this->validator(),
            Router::core(),
            handlers: $this->handlers(),
            kit: fn (): ApiKit => $this->once(ApiKit::class, fn (): ApiKit => new ApiKit($this))
        ));
    }

    /**
     * Builds the controller a core route runs on: each takes these services.
     *
     * @return \Closure(class-string): object
     */
    public function handlers(): \Closure
    {
        return function (string $class): object {
            if ($class === OpenApi::class) {
                return $this->openApi();
            }
            if (!str_starts_with($class, __NAMESPACE__ . '\\controller\\') || !class_exists($class)) {
                throw new \LogicException($class . ' is not a core API controller.');
            }

            return $this->once($class, fn (): object => new $class($this));
        };
    }

    /**
     * Plugin fields, read once from the `api_fields` filter.
     */
    private function fields(): ExtensionMembers
    {
        return $this->once(__FUNCTION__, static fn (): ExtensionMembers => ExtensionMembers::fromHooks(new Validator()));
    }

    /**
     * Core's component schemas and the plugins' `Ext*` ones, built only when a `$ref` needs them.
     */
    private function definitions(): Definitions
    {
        return $this->once(__FUNCTION__, function (): Definitions {
            $ext = ExtensionSchemas::fromHooks();

            return Definitions::lazy([...Schema::names(), ...array_keys($ext)], fn (): array => Schema::components($this->fields()) + $ext);
        });
    }

    private function validator(): Validator
    {
        return $this->once(__FUNCTION__, fn (): Validator => new Validator($this->definitions()));
    }

    private function openApi(): OpenApi
    {
        return $this->once(__FUNCTION__, fn (): OpenApi => OpenApi::forSite($this->router(), $this->definitions(), $this->scopes));
    }

    public function authenticator(): Authenticator
    {
        return $this->once(__FUNCTION__, fn (): Authenticator => new Authenticator(
            $this->access()->keys(),
            new FailureCounter(clock: $this->clock),
            $this->accessTokens(),
            new PageTokenAuth($this->pageTokens(), $this->users, $this->scopes, SiteOrigin::fromSite(), admin: fn (): ?array => AdminSession::admin($this->admins())),
            fn (int $id, string $ip): bool => ($user = $this->users->find($id)) !== null && PageTokenAuth::bannedOnSite($user, $ip)
        ));
    }

    /**
     * Page tokens for the same-site session mode.
     */
    public function pageTokens(): PageTokens
    {
        return $this->access()->pageTokens();
    }

    /**
     * The site preferences every read shares.
     */
    public function facts(): SiteFacts
    {
        return $this->facts ??= SiteFacts::fromSite($this->settings);
    }

    public function links(): Links
    {
        return $this->links ??= new SiteLinks();
    }

    /**
     * A 201 answer whose Location is $path, below /api/{version}/, in the call's version.
     *
     * @param array<mixed>        $data
     * @param array<string,mixed> $extra
     */
    public function created(ApiCall $call, array $data, string $path, array $extra = []): Response
    {
        return Response::created($data, $this->links()->api($path, $call->request()->version()), $extra);
    }

    /**
     * Plugin fields as the serializers add them.
     */
    public function extensions(): Extensions
    {
        return $this->once(__FUNCTION__, fn (): Extensions => new Extensions($this->fields()));
    }

    /**
     * Signs and opens the paging cursors.
     */
    public function cursor(): Cursor
    {
        return $this->once(__FUNCTION__, static fn (): Cursor => new Cursor());
    }

    /**
     * The listing serializer every listing answer shares.
     */
    public function listingSerializer(): ListingSerializer
    {
        return $this->once(__FUNCTION__, fn (): ListingSerializer => new ListingSerializer(
            $this->links(),
            $this->extensions(),
            new CustomFieldSerializer(),
            $this->facts()->hidePhone(),
            $this->facts()->keepOriginal(),
            $this->facts()->contactNeedsSignIn(),
            $this->clock
        ));
    }

    /**
     * The user serializer every user answer shares.
     */
    public function userSerializer(): UserSerializer
    {
        return $this->once(__FUNCTION__, fn (): UserSerializer => new UserSerializer(
            $this->links(),
            $this->extensions(),
            Container::root()->get(RolePolicy::class),
            Container::root()->get(UserRoles::class)
        ));
    }

    /**
     * The request's locale: the asked one, else the one Accept-Language prefers, else the site's default.
     *
     * @throws ProblemException 422 for a locale the site does not have
     */
    public function locale(Request $request): string
    {
        $asked = $request->queryString('locale');
        if ($asked === '') {
            return $this->facts()->acceptedLocale($request->header('Accept-Language')) ?? $this->facts()->defaultLocale();
        }

        return $this->facts()->locale($asked);
    }

    /**
     * The view context for a request: its locale, sparse fieldset and includes.
     *
     * @param string[] $members  the resource's top-level members
     * @param string[] $includes the names `include=` may switch on
     *
     * @throws ProblemException 400 for an unknown field or include, 422 for an unknown locale
     */
    public function context(Request $request, Credential $credential, string $object, array $members, array $includes = []): ViewContext
    {
        $include = $request->queryList('include');
        foreach ($include as $name) {
            if (!in_array($name, $includes, true)) {
                throw ProblemException::field('/include', 'enum', 'is not a known value: ' . $name, 'query');
            }
        }

        return new ViewContext(
            $credential,
            $this->locale($request),
            SparseFieldset::parse($request->queryString('fields'), $members, $this->extensions()->declared(), $object),
            $include,
            ViewContext::PUBLIC,
            $request->version() !== '' ? $request->version() : ApiSettings::PINNED_VERSION
        );
    }

    private function accessTokens(): AccessTokens
    {
        return $this->once(__FUNCTION__, fn (): AccessTokens => new AccessTokens($this->scopes, $this->users, clock: $this->clock));
    }

    public function refreshTokens(): RefreshTokens
    {
        return $this->once(
            __FUNCTION__,
            fn (): RefreshTokens => new RefreshTokens($this->store, $this->scopes, $this->users, $this->settings->refreshDays(), $this->clock, new RefreshRetries())
        );
    }

    public function tokenIssuer(): TokenIssuer
    {
        return $this->once(__FUNCTION__, fn (): TokenIssuer => new TokenIssuer($this->accessTokens(), $this->scopes, $this->clock));
    }

    public function signInTokens(): SignInTokens
    {
        return new SignInTokens($this->tokenIssuer(), $this->refreshTokens());
    }

    /**
     * Admin rows, each loaded once per request: the admin an admin key or admin page token acts
     * for, with the sign-out stamp the page token is checked against.
     */
    public function admins(): MemoisedRows
    {
        return $this->once(__FUNCTION__, static fn (): MemoisedRows => new MemoisedRows(static function (int $id): ?array {
            $row = AdminStore::find($id, ['pk_i_id', 's_name', 's_username', 's_email', 'b_moderator', AuthStamp::COLUMN]);

            return $row === null ? null : Db::stringifyRow($row);
        }));
    }

    public function listingSearch(): ListingSearch
    {
        return $this->once(__FUNCTION__, fn (): ListingSearch => new ListingSearch(
            $this->listingReader(),
            $this->listingQuery(),
            $this->cursor(),
            $this->links(),
            $this->facts(),
            fn (Request $request, Credential $credential): ViewContext => $this->context($request, $credential, 'listing', ListingSerializer::MEMBERS, ListingSerializer::INCLUDES)
        ));
    }

    public function listingReader(): ListingReader
    {
        return $this->once(__FUNCTION__, fn (): ListingReader => new ListingReader(CategoryCatalog::fromSite(), $this->listingSerializer(), $this->users));
    }

    /**
     * Every rate limit the API counts.
     */
    public function ratePolicy(): RatePolicy
    {
        return $this->once(__FUNCTION__, fn (): RatePolicy => new RatePolicy($this->settings));
    }

    public function photoIntake(): PhotoIntake
    {
        return $this->once(__FUNCTION__, fn (): PhotoIntake => new PhotoIntake(
            $this->photoStage ?? PhotoStage::fromSite($this->clock),
            $this->fetcher ?? ImageFetcher::fromSite(),
            $this->limiter,
            $this->ratePolicy(),
            $this->settings->photoUrls(),
            $this->maxPhotoBytes ?? (int) osc_max_size_kb() * 1024
        ));
    }

    public function listingWriter(): ListingWriter
    {
        return $this->once(__FUNCTION__, fn (): ListingWriter => new ListingWriter(new CustomFieldValues(fn (int $category): array => $this->listings()->fields($category)), $this->facts(), $this->listings(), $this->photoRoom()));
    }

    /**
     * Core's listing writes, one for the request.
     */
    public function listings(): ListingService
    {
        return $this->once(__FUNCTION__, static fn (): ListingService => new ListingService());
    }

    public function listingModeration(): ListingModeration
    {
        return $this->once(__FUNCTION__, fn (): ListingModeration => new ListingModeration($this->clock));
    }

    public function fieldService(): FieldService
    {
        return $this->once(__FUNCTION__, fn (): FieldService => FieldService::make($this->facts()->defaultLocale()));
    }

    /**
     * The webhook services, on this kit's clock and settings.
     */
    public function webhooks(): WebhookServices
    {
        return $this->once(__FUNCTION__, fn (): WebhookServices => new WebhookServices($this->clock, $this->settings->webhooksAllowPrivate()));
    }

    /**
     * The `data` of core webhook events.
     */
    public function eventData(): EventData
    {
        return $this->once(__FUNCTION__, fn (): EventData => new EventData(
            $this->listingReader(),
            $this->links(),
            $this->userSerializer(),
            $this->facts(),
            $this->userQuery(),
            $this->commentQuery(),
            $this->clock,
            Container::root()->get(ConversationStore::class)
        ));
    }

    public function listingQuery(): ListingQuery
    {
        return $this->once(__FUNCTION__, fn (): ListingQuery => new ListingQuery($this->clock));
    }

    /**
     * The listings a write may change, each read with its owner.
     */
    public function ownedListings(): OwnedListings
    {
        return $this->once(__FUNCTION__, fn (): OwnedListings => new OwnedListings($this->listingQuery()));
    }

    public function photoRoom(): PhotoRoom
    {
        return $this->once(__FUNCTION__, static fn (): PhotoRoom => new PhotoRoom());
    }

    public function userQuery(): UserQuery
    {
        return $this->once(__FUNCTION__, static fn (): UserQuery => new UserQuery());
    }

    /**
     * Core's account writes: sign-up, profile edits and deletes.
     */
    public function accounts(): AccountService
    {
        return $this->once(__FUNCTION__, static fn (): AccountService => new AccountService());
    }

    public function commentQuery(): CommentQuery
    {
        return $this->once(__FUNCTION__, static fn (): CommentQuery => new CommentQuery());
    }

    public function locationQuery(): LocationQuery
    {
        return $this->once(__FUNCTION__, static fn (): LocationQuery => new LocationQuery());
    }

    public function pageQuery(): PageQuery
    {
        return $this->once(__FUNCTION__, static fn (): PageQuery => new PageQuery());
    }

    public function pageSerializer(): PageSerializer
    {
        return $this->once(__FUNCTION__, fn (): PageSerializer => new PageSerializer($this->facts()->defaultLocale(), \Closure::fromCallable([PageSerializer::class, 'siteUrl'])));
    }

    /**
     * A live page as the API shows it, with its texts per language.
     *
     * @return array{0:array<string,mixed>,1:array<string,array<string,mixed>>} the serialised page and its texts
     *
     * @throws ProblemException 404 when the page does not exist or is not public
     */
    public function page(string $id, string $locale): array
    {
        $query = $this->pageQuery();
        $row   = ProblemException::found($query->find($id), 'page');
        $texts = $query->texts([(int) $row['pk_i_id']])[(int) $row['pk_i_id']] ?? [];

        return [ProblemException::found($this->pageSerializer()->one($row, $texts, $locale), 'page'), $texts];
    }

    public function currencies(): CurrencyService
    {
        return $this->once(__FUNCTION__, static fn (): CurrencyService => CurrencyService::make());
    }

    /**
     * @template T of object
     *
     * @param \Closure(): T $make
     *
     * @return T
     */
    private function once(string $name, \Closure $make): object
    {
        return $this->built[$name] ??= $make();
    }
}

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

use mindstellar\api\auth\PageTokenAuth;
use mindstellar\api\auth\SignInTokens;
use mindstellar\api\serializer\Links;
use mindstellar\api\serializer\ListingSerializer;
use mindstellar\api\serializer\ViewContext;
use mindstellar\listing\ListingQuery;
use mindstellar\user\UserStore;

/**
 * What a plugin handler may use of core's API services, through ApiCall::kit(): listings,
 * the site's links, the caller's view context and signing a user in.
 */
final class ApiKit
{
    public function __construct(private ApiServices $services)
    {
    }

    /**
     * The view context for this call: the caller, version, `locale`, `fields` and `include`.
     *
     * @param string   $object   listing, user or category
     * @param string[] $members  the object's top-level members
     * @param string[] $includes the names `include=` may switch on
     *
     * @throws ProblemException 400 or 422 for an unknown field, include or locale
     *
     * @api
     */
    public function context(ApiCall $call, string $object, array $members, array $includes = []): ViewContext
    {
        return $this->services->context($call->request(), $call->credential(), $object, $members, $includes);
    }

    /**
     * The full listing view for this caller, honouring `fields`, `include` and `locale` as core's listing endpoints do.
     *
     * @throws ProblemException 400 or 422 for an unknown field, include or locale
     *
     * @api
     */
    public function listingContext(ApiCall $call): ViewContext
    {
        return $this->context($call, 'listing', ListingSerializer::MEMBERS, ListingSerializer::INCLUDES);
    }

    /**
     * One listing in the context's view, or null when there is none or the caller may not see
     * it. A hidden one (pending, disabled, spam) is seen only by its owner and by admin keys with `admin:listings`.
     *
     * @api
     *
     * @return array<string,mixed>|null
     */
    public function listing(ApiCall $call, int $id, ViewContext $context): ?array
    {
        $reader = $this->services->listingReader();
        $item   = $reader->row($id, [$call, 'visibleListing']);

        return $item === null ? null : $reader->view($item, $context);
    }

    /**
     * Listings by id in the context's view, in the order given. Missing ones and those the
     * caller may not see are left out.
     *
     * @api
     *
     * @param int[] $ids
     *
     * @return array<int,array<string,mixed>>
     */
    public function listingsById(ApiCall $call, array $ids, ViewContext $context): array
    {
        $ids   = array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        $found = (new ListingQuery())->findMany($ids);
        $rows  = [];
        foreach ($ids as $id) {
            if ($call->canViewListing($found[$id] ?? null)) {
                $rows[] = $found[$id];
            }
        }
        if ($rows === []) {
            return [];
        }
        $reader = $this->services->listingReader();

        return $reader->many($reader->extend($rows, $context), $context);
    }

    /**
     * Sign a user in and answer with their API tokens, as `POST /auth/token` does. For a plugin with its own
     * proof of who the caller is, such as social sign-in: check that proof, limit the tries and run the `before_login` hook first, as none of
     * that is done here.
     *
     * @param string $scope the scopes asked for, space separated; '' for every user scope
     * @param string $label a name for this sign-in, shown in the user's session list
     *
     * @throws ProblemException `api_disabled` or `feature_disabled` while the API or user accounts are off, `invalid_grant`
     *                    for an account that is missing, unconfirmed, suspended or banned, `invalid_scope` for a
     *                    scope no user can hold
     *
     * @api
     */
    public function signIn(ApiCall $call, int $userId, string $scope = '', string $label = ''): Response
    {
        if (!$this->services->settings()->enabled()) {
            throw ProblemException::apiDisabled();
        }
        if (!osc_users_enabled()) {
            throw ProblemException::of('feature_disabled', 'This site has no user accounts.');
        }
        $ip   = $call->request()->ip();
        $this->services->users()->forget($userId);
        $user = $this->services->users()->find($userId);
        if ($user === null || !UserStore::isLive($user) || PageTokenAuth::bannedOnSite($user, $ip)) {
            throw SignInTokens::refused('This account may not sign in.');
        }

        return $this->services->signInTokens()->start($user, $scope, $label, $ip);
    }

    /** @api */
    public function links(): Links
    {
        return $this->services->links();
    }
}

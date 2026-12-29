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

namespace mindstellar\api\auth;

use mindstellar\api\identity\WebIdentity;
use mindstellar\api\Problem;
use mindstellar\api\ProblemException;
use mindstellar\api\Response;
use mindstellar\auth\SignIn;

/**
 * The end of every API sign-in, once the caller proved who the user is.
 */
final class SignInTokens
{
    public function __construct(private TokenIssuer $tokens, private RefreshTokens $refresh)
    {
    }

    /**
     * Start a sign-in and answer with its tokens. Fires `after_login`.
     *
     * @param array<string,mixed> $user  the t_user row of an account that may sign in
     * @param string              $scope the scopes asked for, space separated; '' for all
     *
     * @throws ProblemException when the scope names none a user can hold
     */
    public function start(array $user, string $scope, string $label, string $ip): Response
    {
        try {
            $scopes = $this->tokens->grantable((int) $user['pk_i_id'], $scope);
        } catch (ProblemException) {
            throw ProblemException::from(Problem::make('invalid_scope', 'The scope names no scope a user can hold.', ['error' => 'invalid_scope']));
        }
        WebIdentity::assume($user);
        $grant = $this->refresh->start($user, $scopes, $label, $ip);
        SignIn::complete($user);

        return $this->tokens->answer($user, $scopes, $grant->family(), $grant);
    }

    /**
     * An account that may not sign in, as an OAuth `invalid_grant`.
     */
    public static function refused(string $detail): ProblemException
    {
        return ProblemException::from(Problem::make('invalid_grant', $detail, ['error' => 'invalid_grant']));
    }
}

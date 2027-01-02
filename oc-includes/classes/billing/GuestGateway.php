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

namespace mindstellar\billing;

/**
 * A gateway that can take a guest's order: its return and pay pages open the order for the buyer
 * who holds its link, not only for a signed-in owner. Checkout offers guests only these.
 */
interface GuestGateway extends PaymentGateway
{
}

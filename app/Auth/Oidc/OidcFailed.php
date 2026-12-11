<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use RuntimeException;

/** Why a sign-in elsewhere did not work, for the log; people only hear that it did not. */
final class OidcFailed extends RuntimeException {}

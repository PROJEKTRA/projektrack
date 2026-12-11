<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use RuntimeException;

/** An error as RFC 6749 names it; the message is its code. */
final class OauthError extends RuntimeException {}

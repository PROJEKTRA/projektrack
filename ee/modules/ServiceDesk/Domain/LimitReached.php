<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Illuminate\Validation\ValidationException;

/** An account of the portal wrote more than the company allows (S-1992): nothing is saved, and its text stays in the form. */
final class LimitReached extends ValidationException {}

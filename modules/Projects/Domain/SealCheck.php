<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

/** The outcome of checking an approved status report against the seal in the entry of its approval (BL-118). */
enum SealCheck
{
    /** Nothing to check against: not approved, or an approval entry made before the seal existed. */
    case Skipped;

    case Intact;

    /** The content differs, the entry is missing, doubled or damaged. */
    case Changed;

    /** The application key of the seal is not known any more (dropped from APP_PREVIOUS_KEYS). */
    case KeyUnknown;
}

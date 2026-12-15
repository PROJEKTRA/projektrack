<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SharedLinks;

/**
 * Optional for a SharedLinkTarget whose links are mailed to an address (BL-061):
 * tells the core to whom each link went, so the tenant's policy for external
 * sharing can list the links outside it. Links made without an address, such
 * as one copied by hand, have no entry and are not judged.
 */
interface SharedLinkRecipients
{
    /**
     * @param  list<string>  $linkIds  links of this target type in the current tenant
     * @return array<string, string> link id => the address the link was mailed to
     */
    public function recipients(array $linkIds): array;
}

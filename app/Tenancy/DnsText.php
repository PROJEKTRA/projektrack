<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

/** What a domain says, as the name server of this computer knows them (S-1777). */
class DnsText
{
    /** @return list<string> */
    public function at(string $name): array
    {
        // The dot at the end keeps the search domain of the server out. A name without entries warns.
        $entries = @dns_get_record("{$name}.", DNS_TXT);

        return array_values(array_filter(array_column($entries ?: [], 'txt'), is_string(...)));
    }

    /** @return list<string> the servers a name leads to */
    public function servers(string $name): array
    {
        $six = @dns_get_record("{$name}.", DNS_AAAA);

        return [...(gethostbynamel("{$name}.") ?: []), ...array_values(array_filter(array_column($six ?: [], 'ipv6'), is_string(...)))];
    }
}

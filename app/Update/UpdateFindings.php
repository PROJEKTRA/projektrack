<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Doctor\Finding;
use App\Doctor\FindingSource;

/** What the system check says about the version that runs (S-1876, S-1878). */
final class UpdateFindings implements FindingSource
{
    public function __construct(private readonly VersionList $versions) {}

    public function findings(): array
    {
        $list = $this->versions->read()['list'];
        $findings = [];
        foreach ($list === null ? [] : $this->versions->open($list) as $notice) {
            $findings[] = new Finding('security_notice', VersionList::critical($notice) ? Finding::CRITICAL : Finding::WARNING, false, $notice['number']);
        }
        // Only what is known counts as well.
        if ($findings === [] && $list !== null && ! VersionList::silent($this->versions->knownAt($list))) {
            $findings[] = new Finding('security_notice', Finding::CRITICAL, true);
        }

        return $findings;
    }
}

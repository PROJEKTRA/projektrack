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
    public function __construct(private readonly VersionList $versions, private readonly Place $place) {}

    public function findings(): array
    {
        $findings = [];
        // Everything of all companies lies there with its key: a day, and no longer.
        $oldest = Snapshot::oldest();
        if ($oldest !== null) {
            $findings[] = new Finding('update_snapshot', Finding::CRITICAL, $oldest > now()->subHours(Updates::HOURS + 2)->getTimestamp());
        }
        if ((Updates::state($this->place)['phase'] ?? null) === 'stuck') {
            $findings[] = new Finding('update_stuck', Finding::CRITICAL, false);
        }
        ['list' => $list, 'problem' => $problem] = $this->versions->read();
        // Somebody who holds the list back, or serves the old one, would hide a notice from who relies on it.
        if ($this->versions->on() && ($problem !== null || ($list === null ? $this->versions->state()['problem'] !== null : VersionList::silent($this->versions->knownAt($list))))) {
            $findings[] = new Finding('version_list', Finding::WARNING, false);
        }
        $open = $list === null ? [] : $this->versions->open($list);
        foreach ($open as $notice) {
            $findings[] = new Finding('security_notice', VersionList::critical($notice) ? Finding::CRITICAL : Finding::WARNING, false, $notice['number']);
        }
        // Only what is known counts as well.
        if ($open === [] && $list !== null && ! VersionList::silent($this->versions->knownAt($list))) {
            $findings[] = new Finding('security_notice', Finding::CRITICAL, true);
        }

        return $findings;
    }
}

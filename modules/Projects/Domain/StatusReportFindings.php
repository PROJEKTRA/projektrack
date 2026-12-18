<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Doctor\CheckResults;
use App\Doctor\Finding;
use App\Doctor\FindingSource;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * The seals of approved status reports, for the doctor (BL-118): every approved
 * report of all tenants is checked against the keyed hash of its approval, in
 * chunks by id. A run has a time budget; when it ends first, the next run goes
 * on after the last report checked (the position is kept after every chunk in
 * the check results), so every report is reached in the end. A report that
 * fails is critical and named by its id, never by text, with the word key
 * behind it when only the application key of its seal is unknown. A failure
 * of the last complete pass stays listed until the pass has been over its
 * report again. A report whose stored data cannot be checked at all counts as
 * failed. The detail states how many reports were checked of all and how many
 * were verified: reports from before the seal existed are checked, not
 * verified. Runs in the doctor only, never when a report is read.
 */
final readonly class StatusReportFindings implements FindingSource
{
    public const float BUDGET = 20.0;

    public const int CHUNK = 200;

    private const string STATE = 'status_reports.seal';

    /** Ids named in the detail of the finding. */
    private const int NAMED = 10;

    /** Ids kept in the check results, so a flood of failures cannot grow them without end. */
    private const int KEPT = 200;

    public function __construct(
        private StatusReports $reports,
        private CheckResults $results,
        private float $budget = self::BUDGET,
        private int $chunk = self::CHUNK,
    ) {}

    public function findings(): array
    {
        // Across tenants on purpose: the doctor belongs to the installation, and each seal is read from the audit entries of its own tenant.
        $approved = fn () => StatusReport::withoutGlobalScopes()->where('status', 'approved');
        $total = $approved()->count();
        if ($total === 0) {
            return [];
        }

        $state = $this->results->get(self::STATE)['result'] ?? [];
        $cursor = is_string($state['cursor'] ?? null) ? $state['cursor'] : '';
        $checked = is_int($state['checked'] ?? null) ? $state['checked'] : 0;
        $verified = is_int($state['verified'] ?? null) ? $state['verified'] : 0;
        $found = $this->ids($state['found'] ?? null);
        $carried = $this->ids($state['failed'] ?? null);
        $complete = true;
        $start = hrtime(true);

        $query = $approved();
        if ($cursor !== '') {
            $query->where('id', '>', $cursor);
        }
        $query->chunkById($this->chunk, function (Collection $batch) use (&$cursor, &$checked, &$verified, &$found, &$complete, $carried, $start): bool {
            foreach ($batch as $report) {
                $checked++;
                try {
                    $outcome = $this->reports->check($report);
                } catch (Throwable) {
                    $outcome = SealCheck::Changed;
                }
                match ($outcome) {
                    SealCheck::Intact => $verified++,
                    SealCheck::Changed => $found[$report->id] = false,
                    SealCheck::KeyUnknown => $found[$report->id] = true,
                    SealCheck::Skipped => null,
                };
                $cursor = $report->id;
            }
            $this->save($cursor, $checked, $verified, $found, $carried);
            if ((hrtime(true) - $start) / 1e9 >= $this->budget) {
                $complete = false;

                return false;
            }

            return true;
        });

        // What the last complete pass found stays listed until this pass is past it.
        $shown = $found;
        if (! $complete) {
            foreach ($carried as $id => $unknown) {
                if (strcmp($id, $cursor) > 0 && ! isset($shown[$id])) {
                    $shown[$id] = $unknown;
                }
            }
        } else {
            $this->save('', 0, 0, [], $found);
        }
        ksort($shown, SORT_STRING);
        $names = [];
        foreach ($shown as $id => $unknown) {
            $names[] = $unknown ? "{$id} key" : $id;
        }
        $detail = "checked {$checked}/{$total}, verified {$verified}".($shown === [] ? '' : ', failed '.count($shown).': '.implode(', ', array_slice($names, 0, self::NAMED)));

        return [new Finding('status_reports', Finding::CRITICAL, $shown === [], $detail)];
    }

    /**
     * @param  array<string, bool>  $found  failed in this pass: id => only the key is unknown
     * @param  array<string, bool>  $failed  failed in the pass before
     */
    private function save(string $cursor, int $checked, int $verified, array $found, array $failed): void
    {
        $this->results->put(self::STATE, [
            'cursor' => $cursor,
            'checked' => $checked,
            'verified' => $verified,
            'found' => array_slice($found, 0, self::KEPT, true),
            'failed' => array_slice($failed, 0, self::KEPT, true),
        ]);
    }

    /** @return array<string, bool> */
    private function ids(mixed $stored): array
    {
        $ids = [];
        foreach (is_array($stored) ? $stored : [] as $id => $unknown) {
            if (is_string($id) && is_bool($unknown)) {
                $ids[$id] = $unknown;
            }
        }

        return array_slice($ids, 0, self::KEPT, true);
    }
}

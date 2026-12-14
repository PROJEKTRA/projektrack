<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The checklist of a task (BL-097). The caller has already asked whether the
 * person may edit the task.
 */
final class Checks
{
    public function add(Issue $issue, string $text): IssueCheck
    {
        return DB::transaction(function () use ($issue, $text): IssueCheck {
            $lines = IssueCheck::query()->where('issue_id', $issue->id);
            if ((clone $lines)->count() >= IssueCheck::MOST) {
                throw ValidationException::withMessages(['text' => __('work:errors.checks', ['max' => IssueCheck::MOST])]);
            }
            $last = $lines->max('sort_order');
            $line = IssueCheck::query()->create(['issue_id' => $issue->id, 'text' => $text, 'done' => false, 'sort_order' => (is_numeric($last) ? (int) $last : 0) + 1]);
            $this->touched($issue);

            return $line;
        });
    }

    /** @param array{text?: string, done?: bool} $change */
    public function change(Issue $issue, string $line, array $change): void
    {
        IssueCheck::query()->where('issue_id', $issue->id)->findOrFail($line)->fill($change)->save();
        $this->touched($issue);
    }

    public function remove(Issue $issue, string $line): void
    {
        IssueCheck::query()->where('issue_id', $issue->id)->findOrFail($line)->delete();
        $this->touched($issue);
    }

    /** Somebody worked on the task: it does not stand still. */
    private function touched(Issue $issue): void
    {
        Issue::query()->whereKey($issue->id)->update(['updated_at' => now()]);
    }
}

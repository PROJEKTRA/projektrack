<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The checklist of a task (BL-097). The caller has already asked whether the
 * person may edit the task.
 */
final class Checks
{
    public function __construct(private readonly Issues $issues) {}

    public function add(Issue $issue, string $text, User $actor): IssueCheck
    {
        return DB::transaction(function () use ($issue, $text, $actor): IssueCheck {
            // Two additions at once wait for each other, so the limit holds.
            Issue::query()->whereKey($issue->id)->lockForUpdate()->first();
            $lines = IssueCheck::query()->where('issue_id', $issue->id);
            if ((clone $lines)->count() >= IssueCheck::MOST) {
                throw ValidationException::withMessages(['text' => __('work:errors.checks', ['max' => IssueCheck::MOST])]);
            }
            $last = $lines->max('sort_order');
            $line = IssueCheck::query()->create(['issue_id' => $issue->id, 'text' => $text, 'done' => false, 'sort_order' => (is_numeric($last) ? (int) $last : 0) + 1]);
            $this->touched($issue, null, self::said($line), $actor);

            return $line;
        });
    }

    /** @param array{text?: string, done?: bool} $change */
    public function change(Issue $issue, string $line, array $change, User $actor): void
    {
        DB::transaction(function () use ($issue, $line, $change, $actor): void {
            $check = IssueCheck::query()->where('issue_id', $issue->id)->lockForUpdate()->findOrFail($line);
            $before = self::said($check);
            $check->fill($change)->save();
            if ($check->wasChanged()) {
                $this->touched($issue, $before, self::said($check), $actor);
            }
        });
    }

    public function remove(Issue $issue, string $line, User $actor): void
    {
        DB::transaction(function () use ($issue, $line, $actor): void {
            $check = IssueCheck::query()->where('issue_id', $issue->id)->findOrFail($line);
            $this->touched($issue, self::said($check), null, $actor);
            $check->delete();
        });
    }

    private static function said(IssueCheck $check): string
    {
        return ($check->done ? '☑ ' : '☐ ').$check->text;
    }

    /** Into the history of the task; and somebody worked on it, so it does not stand still. */
    private function touched(Issue $issue, ?string $before, ?string $after, User $actor): void
    {
        $this->issues->note($issue, 'checklist', $before, $after, $actor);
        Issue::query()->whereKey($issue->id)->update(['updated_at' => now()]);
    }
}

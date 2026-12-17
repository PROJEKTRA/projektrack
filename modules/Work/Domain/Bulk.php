<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Validation\ValidationException;

/**
 * The same change on many tasks (PRD-TASK-07). Each task is changed for
 * itself: what one of them refuses does not stop the others.
 *
 * @phpstan-import-type Values from Issues
 */
final class Bulk
{
    public const int MAX = 200;

    public function __construct(private readonly Issues $issues, private readonly IssueReader $reader, private readonly Access $access) {}

    /**
     * @param  list<string>  $ids
     * @param  Values  $values
     * @param  list<string>  $add  labels
     * @param  list<string>  $remove  labels
     * @param  string|null  $status  key of the status to get to
     * @return array{changed: int, refused: list<array{key: string, why: string}>}
     */
    public function change(array $ids, array $values, array $add, array $remove, ?string $status, User $user, int $shift = 0): array
    {
        $changed = 0;
        $refused = [];
        foreach ($this->access->visible(Issue::query(), $user)->whereIn('id', $ids)->orderBy('project_id')->orderBy('no')->get() as $issue) {
            $may = fn (string $permission): bool => $this->access->may($user, $permission, $issue->project_id);
            $fields = array_diff(array_keys($values), ['assignee_id']);
            $right = $may('work.bulk_edit') && (($fields === [] && $add === [] && $remove === [] && $shift === 0) || $may('work.edit')) && (! array_key_exists('assignee_id', $values) || $may('work.assign')) && ($status === null || $may('work.transition'));
            if (! $right) {
                $refused[] = ['key' => $this->reader->key($issue), 'why' => (string) __('work:errors.bulk_right')];

                continue;
            }
            // Each task moves its own dates; one without any has nothing to move.
            $own = $values;
            if ($shift !== 0) {
                foreach (['start_date' => $issue->start_date, 'due_date' => $issue->due_date] as $field => $day) {
                    if ($day !== null) {
                        $own[$field] = $day->copy()->addDays($shift)->toDateString();
                    }
                }
                if ($issue->start_date === null && $issue->due_date === null) {
                    $refused[] = ['key' => $this->reader->key($issue), 'why' => (string) __('work:errors.bulk_no_date')];

                    continue;
                }
            }
            try {
                if ($own !== [] || $add !== [] || $remove !== []) {
                    $labels = $add === [] && $remove === [] ? null : array_values(array_unique([...array_diff(Lists::strings($issue->labels()->pluck('name')), array_map(mb_strtolower(...), $remove)), ...$add]));
                    // Shifted days are reckoned from what was read, so that must still stand.
                    // As it is after the change: a new type may already have brought the chosen status.
                    $issue = $this->issues->change($issue->id, $own, $labels, $shift === 0 ? null : $issue->lock_version, $user);
                }
                if ($status !== null && $issue->status !== $status) {
                    $this->issues->move($issue->id, $status, true, null, $user);
                }
                $changed++;
            } catch (ValidationException $e) {
                $refused[] = ['key' => $this->reader->key($issue), 'why' => $e->validator->errors()->first()];
            }
        }

        return ['changed' => $changed, 'refused' => $refused];
    }
}

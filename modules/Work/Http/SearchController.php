<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\Strings;
use App\Models\User;
use App\Support\Lists;
use App\Support\TextTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Bulk;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\IssueSheet;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlWords;
use Modules\Work\Domain\WorkFilter;

/**
 * What goes with the list of tasks: words of the query language, kept
 * filters, files and changes of many tasks at once (PRD-TASK-06, PRD-TASK-07).
 */
class SearchController extends Controller
{
    public function words(Request $request, PqlWords $words): JsonResponse
    {
        return response()->json(['fields' => $words->offer($this->currentUser($request))]);
    }

    public function export(Request $request, Access $access, IssueReader $reader, IssueSheet $sheet, AuditLog $audit, Strings $strings): Response|RedirectResponse
    {
        try {
            return self::file($request, $access, $reader, $sheet, $audit, $strings, $this->currentUser($request));
        } catch (PqlError $e) {
            throw ValidationException::withMessages(['pql' => $e->getMessage()]);
        }
    }

    public function bulk(Request $request, Bulk $bulk): RedirectResponse
    {
        $result = self::many($request, $bulk, $this->currentUser($request));
        $message = [__('work:toast.bulk', ['n' => $result['changed']])];
        foreach (array_slice($result['refused'], 0, 5) as $r) {
            $message[] = "{$r['key']}: {$r['why']}";
        }
        if (count($result['refused']) > 5) {
            $message[] = __('work:toast.bulk_more', ['n' => count($result['refused']) - 5]);
        }
        Inertia::flash('toast', ['type' => $result['refused'] === [] ? 'success' : 'warning', 'message' => implode(' ', $message)]);

        return back();
    }

    public function store(Request $request, Filters $filters): RedirectResponse
    {
        self::keep($request, null, $filters, $this->currentUser($request));

        return back();
    }

    public function update(Request $request, string $filter, Filters $filters): RedirectResponse
    {
        self::keep($request, $filter, $filters, $this->currentUser($request));

        return back();
    }

    public function destroy(Request $request, string $filter, Filters $filters): RedirectResponse
    {
        $filters->delete($filter, $this->currentUser($request));

        return back();
    }

    public function tile(Request $request, string $filter, Filters $filters): RedirectResponse
    {
        $filters->tile($filter, $request->boolean('tile'), $this->currentUser($request));

        return back();
    }

    // Shared by the web routes and the API.

    /** @throws PqlError */
    public static function file(Request $request, Access $access, IssueReader $reader, IssueSheet $sheet, AuditLog $audit, Strings $strings, User $user): Response
    {
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        [$head, $rows] = $sheet->table(IssueController::found($request, $access, $reader, $user), $user);
        $audit->record('work.exported', null, ['format' => $format, 'count' => count($rows)], $user);

        return TextTable::response('tasks-'.now()->format('Ymd-His'), $format, $head, $rows, $strings->direction(App::getLocale()) === 'rtl');
    }

    /** @return array{changed: int, refused: list<array{key: string, why: string}>} */
    public static function many(Request $request, Bulk $bulk, User $user): array
    {
        $request->validate(['ids' => ['required', 'list', 'max:'.Bulk::MAX], 'ids.*' => ['string', 'ulid'], 'status' => ['sometimes', 'nullable', 'string', 'max:40'], 'add_labels' => ['sometimes', 'list', 'max:20'], 'add_labels.*' => ['string', 'max:40'], 'remove_labels' => ['sometimes', 'list', 'max:20'], 'remove_labels.*' => ['string', 'max:40'], 'shift_days' => ['sometimes', 'nullable', 'integer', 'between:-365,365', 'prohibits:start_date,due_date']]);
        [$values] = IssueController::values($request, false);
        // A title or a parent is of one task.
        $values = array_intersect_key($values, array_flip(['assignee_id', 'priority', 'sprint_id', 'release_id', 'due_date', 'start_date', 'work_package_id', 'issue_type_id']));
        $status = $request->filled('status') ? $request->string('status')->toString() : null;
        [$add, $remove] = [Lists::strings($request->array('add_labels')), Lists::strings($request->array('remove_labels'))];
        $shift = $request->integer('shift_days');
        if ($values === [] && $status === null && $add === [] && $remove === [] && $shift === 0) {
            throw ValidationException::withMessages(['ids' => __('work:errors.bulk_nothing')]);
        }

        return $bulk->change(Lists::strings($request->array('ids')), $values, $add, $remove, $status, $user, $shift);
    }

    public static function keep(Request $request, ?string $id, Filters $filters, User $user): WorkFilter
    {
        $parts = [...IssueController::FILTERS, ...Filters::LOOK];
        $request->validate(['name' => ['required', 'string', 'max:80'], 'pql' => ['nullable', 'string', 'max:4000'], 'shared' => ['required', 'boolean'], 'look' => ['sometimes', 'array'],
            ...array_fill_keys(array_map(fn (string $part): string => "look.{$part}", $parts), ['nullable', 'string', 'max:200']),
            'look.view' => ['nullable', Rule::in(['board', 'calendar', 'timeline'])]]);
        // Only what belongs to a list; an empty part says nothing.
        $look = $request->has('look') ? [] : null;
        foreach ($look === null ? [] : $parts as $part) {
            if ($request->filled("look.{$part}")) {
                $look[$part] = $request->string("look.{$part}")->toString();
            }
        }

        return $filters->save($id, $request->string('name')->trim()->toString(), $request->string('pql')->trim()->toString(), $look, $request->boolean('shared'), $user);
    }
}

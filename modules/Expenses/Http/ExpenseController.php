<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TextTable;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpenseRate;
use Modules\Expenses\Domain\Expenses;
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-import-type ExpenseData from Expenses
 */
class ExpenseController extends Controller
{
    /** Rows per page of an approver. */
    private const int LIMIT = 500;

    /** Rows of an export. */
    private const int EXPORT_LIMIT = 5000;

    public function index(Request $request, Expenses $expenses, ProjectDirectory $projects, TenantContext $tenant): Response
    {
        $user = $this->currentUser($request);
        $month = self::month($request, $expenses);
        $today = $expenses->today();
        // The page asks again with the day of the expense, so one of last month finds its project.
        $on = $request->query('on');
        $on = is_string($on) && Validator::make(['on' => $on], ['on' => ['date_format:Y-m-d', 'after:1999-12-31', 'before_or_equal:'.$today]])->passes() ? $on : $today;

        return Inertia::render('Expenses::Expenses', [
            ...self::around($month),
            'expenses' => self::own($user, $month, $projects),
            'projects' => $user->can('expenses.submit') ? array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], array_values($expenses->projectsOf($user, $on))) : [],
            // Also ended ones, for expenses of days before; the server checks the day.
            'rates' => ExpenseRateController::all(),
            'types' => Expense::TYPES,
            'rated' => Expense::RATED,
            'currency' => $tenant->current()->base_currency,
            'today' => $today,
            'canSubmit' => $user->can('expenses.submit'),
            'tabs' => self::tabs($user),
        ]);
    }

    public function store(Request $request, Expenses $expenses): RedirectResponse
    {
        [$data, $receipt] = self::input($request);
        $expense = $expenses->enter($this->currentUser($request), $data, $receipt);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.saved')]);

        return to_route('expenses.index', ['month' => $expense->spent_on->format('Y-m')]);
    }

    public function update(Request $request, string $expense, Expenses $expenses): RedirectResponse
    {
        [$data, $receipt] = self::input($request);
        $saved = $expenses->change(Expense::query()->findOrFail($expense), $this->currentUser($request), $data, $receipt);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.saved')]);

        return to_route('expenses.index', ['month' => $saved->spent_on->format('Y-m')]);
    }

    public function destroy(Request $request, string $expense, Expenses $expenses): RedirectResponse
    {
        $expenses->remove(Expense::query()->findOrFail($expense), $this->currentUser($request));

        return back();
    }

    public function submit(Request $request, Expenses $expenses): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.submitted', ['count' => $expenses->submit($this->currentUser($request), self::ids($request))])]);

        return back();
    }

    public function approvals(Request $request, Expenses $expenses, ProjectDirectory $projects, BilledExpenses $billed): Response
    {
        $user = $this->currentUser($request);
        self::ensureApprover($user);
        $month = self::month($request, $expenses);

        return Inertia::render('Expenses::Approvals', [
            ...self::around($month),
            'waiting' => self::waiting($user, $expenses, $projects),
            'decided' => self::decided($user, $month, self::payment($request), $expenses, $projects, $billed),
            'payment' => self::payment($request),
            'canPay' => $expenses->mayPayBack($user),
            'today' => $expenses->today(),
            'limit' => self::LIMIT,
            // Sent back with a decision, so nothing handed in again meanwhile is approved unseen.
            'seen' => now()->toIso8601String(),
            'tabs' => self::tabs($user),
        ]);
    }

    public function decide(Request $request, Expenses $expenses): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.decided', ['count' => self::decision($request, $this->currentUser($request), $expenses)])]);

        return back();
    }

    public function payBack(Request $request, Expenses $expenses): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.paid_back', ['count' => self::paying($request, $this->currentUser($request), $expenses)])]);

        return back();
    }

    public function undoPayBack(Request $request, Expenses $expenses): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:toast.paid_back_undone', ['count' => self::undoing($request, $this->currentUser($request), $expenses)])]);

        return back();
    }

    public function export(Request $request, Expenses $expenses, ProjectDirectory $projects, AuditLog $audit): HttpResponse
    {
        return self::exportFile($request, $this->currentUser($request), $expenses, $projects, $audit);
    }

    public function receipt(Request $request, string $expense, Expenses $expenses, FileStore $files): StreamedResponse
    {
        return $files->download($expenses->receipt(Expense::query()->findOrFail($expense), $this->currentUser($request)), $request->boolean('inline'));
    }

    // What follows is shared by the web routes and the API.

    public static function ensureApprover(User $user): void
    {
        abort_unless(self::tabs($user)['approve'], 403);
    }

    public static function decision(Request $request, User $user, Expenses $expenses): int
    {
        self::ensureApprover($user);
        $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:500'], 'seen' => ['nullable', 'date']]);
        $ids = self::ids($request);

        return $request->string('decision')->toString() === 'approve' ? $expenses->approve($user, $ids, $request->date('seen')) : $expenses->giveBack($user, $ids, $request->string('reason')->toString());
    }

    public static function paying(Request $request, User $user, Expenses $expenses): int
    {
        $request->validate(['paid_back_on' => ['required', 'date_format:Y-m-d', 'after:1999-12-31']]);
        $ids = self::ids($request);

        return $expenses->payBack($user, $ids, $request->string('paid_back_on')->toString());
    }

    public static function undoing(Request $request, User $user, Expenses $expenses): int
    {
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $ids = self::ids($request);

        return $expenses->undoPayBack($user, $ids, $request->string('reason')->toString());
    }

    /** The month of approved expenses as a file; what the filter "payment" shows is what the file holds. */
    public static function exportFile(Request $request, User $user, Expenses $expenses, ProjectDirectory $projects, AuditLog $audit): HttpResponse
    {
        abort_unless($expenses->mayPayBack($user), 403);
        $request->validate(['format' => ['sometimes', Rule::in(TextTable::FORMATS)]]);
        $month = self::month($request, $expenses);
        $payment = self::payment($request);
        $format = $request->string('format')->toString() ?: 'csv';
        $found = self::approvedIn($user, $expenses, $month, $payment)->limit(self::EXPORT_LIMIT + 1)->get();
        if ($found->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['format' => __('core:list.too_many', ['count' => self::EXPORT_LIMIT])]);
        }
        $audit->record('expenses.exported', null, ['format' => $format, 'month' => $month, 'payment' => $payment ?? 'all', 'count' => $found->count()], $user);
        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $head = array_map(fn (string $c): string => __("expenses:field.{$c}"), ['spent_on', 'person', 'project', 'type', 'description', 'amount_minor', 'tax_minor', 'currency', 'status', 'paid_back_on']);

        return TextTable::response("expenses-{$month}", $format, $head, array_map(fn (array $r): array => [
            $text($r['spent_on']), $text($r['person'] ?? ''), $text($r['project']), __('expenses:type.'.$text($r['type'])), $text($r['description']), $text($r['amount_minor']), $text($r['tax_minor']), $text($r['currency']),
            __($r['paid_back_on'] === null ? 'expenses:payment.open' : 'expenses:payment.paid'), $text($r['paid_back_on']),
        ], self::rows($found, $projects, true)));
    }

    /** "open" or "paid" as asked for; anything else shows all. */
    public static function payment(Request $request): ?string
    {
        $payment = $request->query('payment');

        return $payment === 'open' || $payment === 'paid' ? $payment : null;
    }

    /** @return list<string> */
    public static function ids(Request $request): array
    {
        $request->validate(['ids' => ['required', 'list', 'min:1', 'max:500'], 'ids.*' => ['ulid']]);

        return array_values(array_map(strtolower(...), array_filter($request->array('ids'), is_string(...))));
    }

    /** @return array{0: ExpenseData, 1: UploadedFile|null} */
    public static function input(Request $request): array
    {
        $number = 'regex:/^\d{1,10}([.,]\d{1,3})?\z/';
        /** @var array{project_id: string, type: string, spent_on: string, description: string, quantity?: string|null, rate_id?: string|null, amount?: string|null, tax?: string|null, currency?: string|null} $data */
        $data = Validator::make($request->all(), [
            'project_id' => ['required', 'ulid'], 'type' => ['required', Rule::in(Expense::TYPES)], 'spent_on' => ['required', 'date_format:Y-m-d', 'after:1999-12-31'], 'description' => ['required', 'string', 'max:191'],
            'quantity' => ['nullable', 'string', 'regex:/^\d{1,6}([.,]\d{1,2})?\z/'], 'rate_id' => ['nullable', 'ulid'], 'amount' => ['nullable', 'string', $number], 'tax' => ['nullable', 'string', $number], 'currency' => ['nullable', 'string', 'size:3'],
            'rebillable' => ['sometimes', 'boolean'], 'receipt' => ['nullable', 'file'],
        ])->validate();
        $decimal = fn (?string $value): ?string => $value === null ? null : str_replace(',', '.', $value);
        $receipt = $request->file('receipt');

        return [[
            'project_id' => strtolower($data['project_id']), 'type' => $data['type'], 'spent_on' => $data['spent_on'], 'description' => $data['description'], 'quantity' => $decimal($data['quantity'] ?? null),
            'rate_id' => isset($data['rate_id']) ? strtolower($data['rate_id']) : null, 'amount' => $decimal($data['amount'] ?? null), 'tax' => $decimal($data['tax'] ?? null), 'currency' => isset($data['currency']) ? strtoupper($data['currency']) : null,
            'rebillable' => $request->boolean('rebillable', true),
        ], $receipt instanceof UploadedFile ? $receipt : null];
    }

    /** The month asked for ("month", YYYY-MM), else this one. */
    public static function month(Request $request, Expenses $expenses): string
    {
        $month = $request->query('month');

        return is_string($month) && preg_match('/^20\d\d-(0[1-9]|1[0-2])\z/', $month) === 1 ? $month : substr($expenses->today(), 0, 7);
    }

    /** @return list<array<string, mixed>> */
    public static function own(User $user, string $month, ProjectDirectory $projects): array
    {
        return self::rows(self::inMonth(Expense::query()->where('user_id', $user->id), $month)->get(), $projects, false);
    }

    /** @return list<array<string, mixed>> */
    public static function waiting(User $user, Expenses $expenses, ProjectDirectory $projects): array
    {
        return self::rows($expenses->decidableBy($user)->where('status', 'submitted')->orderBy('user_id')->orderBy('spent_on')->orderBy('id')->limit(self::LIMIT)->get(), $projects, true);
    }

    /** @return list<array<string, mixed>> approved expenses of a month and the invoice that holds them */
    private static function decided(User $user, string $month, ?string $payment, Expenses $expenses, ProjectDirectory $projects, BilledExpenses $billed): array
    {
        $rows = self::approved($user, $month, $payment, $expenses, $projects);
        $invoices = $billed->invoices(array_map(fn (array $r): string => is_string($r['id']) ? $r['id'] : '', $rows));
        $link = $user->can('invoices.view');

        return array_map(function (array $r) use ($invoices, $link): array {
            $invoice = is_string($r['id']) ? ($invoices[$r['id']] ?? null) : null;

            return [...$r, 'invoice' => $invoice === null ? null : ['number' => $invoice['number'], 'href' => $link ? route('invoices.show', $invoice['id'], absolute: false) : null]];
        }, $rows);
    }

    /** @return list<array<string, mixed>> approved expenses of a month, all, the open ones or the paid back ones */
    public static function approved(User $user, string $month, ?string $payment, Expenses $expenses, ProjectDirectory $projects): array
    {
        return self::rows(self::approvedIn($user, $expenses, $month, $payment)->limit(self::LIMIT)->get(), $projects, true);
    }

    /** @return Builder<Expense> */
    private static function approvedIn(User $user, Expenses $expenses, string $month, ?string $payment): Builder
    {
        return self::inMonth($expenses->decidableBy($user)->where('status', 'approved'), $month)
            ->when($payment === 'open', fn (Builder $q) => $q->whereDoesntHave('payment'))->when($payment === 'paid', fn (Builder $q) => $q->whereHas('payment'));
    }

    /**
     * @param  Builder<Expense>  $query
     * @return Builder<Expense>
     */
    private static function inMonth(Builder $query, string $month): Builder
    {
        $first = CarbonImmutable::createFromFormat('!Y-m-d', "{$month}-01", 'UTC');

        return $query->whereDate('spent_on', '>=', "{$month}-01")->whereDate('spent_on', '<=', (string) $first?->endOfMonth()->toDateString())->orderBy('spent_on')->orderBy('id');
    }

    /**
     * @param  Collection<int, Expense>  $expenses
     * @return list<array<string, mixed>>
     */
    private static function rows(Collection $expenses, ProjectDirectory $projects, bool $people): array
    {
        $names = $people ? User::query()->whereIn('id', $expenses->pluck('user_id')->unique()->values())->get()->keyBy('id') : null;
        $expenses->loadMissing('payment');
        $of = $projects->projects(array_values($expenses->map(fn (Expense $e): string => $e->project_id)->unique()->all()));

        return array_values($expenses->map(fn (Expense $e): array => [
            ...$e->only(['id', 'project_id', 'type', 'description', 'quantity', 'rate_id', 'unit_rate', 'amount_minor', 'tax_minor', 'currency', 'rebillable', 'status', 'reject_reason']),
            'spent_on' => $e->spent_on->toDateString(), 'project' => $of[$e->project_id]['name'] ?? '', 'receipt' => $e->receipt_id !== null, 'paid_back_on' => $e->payment?->paid_back_on->toDateString(),
            ...($names === null ? [] : ['person' => $names->get($e->user_id)->name ?? '']),
        ])->all());
    }

    /** @return array{id: string, type: string, name: string, rate: string, currency: string, valid_from: string, valid_to: string|null} */
    public static function rate(ExpenseRate $rate): array
    {
        return ['id' => $rate->id, 'type' => $rate->type, 'name' => $rate->name, 'rate' => $rate->rate, 'currency' => $rate->currency, 'valid_from' => $rate->valid_from->toDateString(), 'valid_to' => $rate->valid_to?->toDateString()];
    }

    /** @return array{own: bool, approve: bool, manage: bool} */
    public static function tabs(User $user): array
    {
        return ['own' => $user->can('expenses.view'), 'approve' => in_array('expenses.approve', app(Permissions::class)->anywhere($user), true), 'manage' => $user->can('expenses.types.manage')];
    }

    /** @return array{month: string, previous: string, next: string} */
    private static function around(string $month): array
    {
        $first = CarbonImmutable::parse("{$month}-01", 'UTC');

        return ['month' => $month, 'previous' => $first->subMonth()->format('Y-m'), 'next' => $first->addMonth()->format('Y-m')];
    }
}

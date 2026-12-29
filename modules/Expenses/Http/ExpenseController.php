<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Audit\AuditLog;
use App\Authorization\OnBehalf;
use App\Authorization\StandIn;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\SavedViews\MovingMonth;
use App\SavedViews\SavedViews;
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
use Modules\Expenses\Domain\UndoneExpensePayment;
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
            // The quick action of the dashboard opens the dialog at once (S-1742).
            'newDialog' => $request->boolean('new') && $user->can('expenses.submit'),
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

    public function approvals(Request $request, Expenses $expenses, ProjectDirectory $projects, BilledExpenses $billed, ExpenseViews $views): Response
    {
        $user = $this->currentUser($request);
        self::ensureApprover($user);
        $month = self::month($request, $expenses);
        $address = array_filter($views->fit($request->query(), $user, ''), is_string(...));

        return Inertia::render('Expenses::Approvals', [
            ...self::around($month),
            'waiting' => self::waiting($user, $expenses, $projects, $address),
            // Only the waiting ones, or with the approved ones of the month (S-1852).
            'decided' => $address['state'] ?? null ? [] : self::decided($user, $month, self::payment($request), $expenses, $projects, $billed, $address),
            'payment' => self::payment($request),
            'address' => (object) $address,
            'choices' => $views->choices($user),
            'saved' => app(SavedViews::class)->bar('expenses', $user, $request),
            'canPay' => $expenses->mayPayBack($user),
            // Whose deputy the user is today (S-1844).
            'standsFor' => array_map(fn (StandIn $s): array => ['name' => $s->person->name, 'until' => $s->until], app(OnBehalf::class)->people($user, 'expenses.approve')),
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

        return $request->string('decision')->toString() === 'approve' ? $expenses->approve($user, $ids, $request->date('seen')?->utc()) : $expenses->giveBack($user, $ids, $request->string('reason')->toString());
    }

    public static function paying(Request $request, User $user, Expenses $expenses): int
    {
        // Plain text: no control characters, so no line break in a spreadsheet.
        $request->validate(['paid_back_on' => ['required', 'date_format:Y-m-d', 'after:1999-12-31'], 'reference' => ['nullable', 'string', 'max:120', 'regex:/^[^\p{Cc}]*\z/u']]);
        $ids = self::ids($request);
        $reference = $request->input('reference');

        return $expenses->payBack($user, $ids, $request->string('paid_back_on')->toString(), is_string($reference) && $reference !== '' ? $reference : null);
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
        $only = self::only($request);
        $format = $request->string('format')->toString() ?: 'csv';
        $found = self::narrowed(self::approvedIn($user, $expenses, $month, $payment), $only)->limit(self::EXPORT_LIMIT + 1)->get();
        if ($found->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['format' => __('core:list.too_many', ['count' => self::EXPORT_LIMIT])]);
        }
        // The open ones are listed whatever the month was spent in, so no month is named for them.
        $audit->record('expenses.exported', null, ['format' => $format, 'month' => $payment === 'open' ? null : $month, 'payment' => $payment ?? 'all', 'count' => $found->count(), ...$only], $user);
        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        // Money goes to others: no language that nobody has read (S-1773).
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $head = array_map(fn (string $c): string => __("expenses:field.{$c}", [], $locale), ['id', 'spent_on', 'person', 'project', 'type', 'description', 'quantity', 'unit_rate', 'amount_minor', 'amount_decimal', 'tax_minor', 'tax_decimal', 'currency', 'receipt', 'approved_by', 'approved_at', 'status', 'paid_back_on', 'paid_by', 'reference']);
        $found->loadMissing('payment');
        $approvedAt = $found->mapWithKeys(fn (Expense $e): array => [$e->id => $e->decided_at ?? $e->approved_at]);
        $payers = $found->mapWithKeys(fn (Expense $e): array => [$e->id => $e->payment?->paid_by]);
        $names = User::query()->whereIn('id', [...$found->pluck('decided_by')->all(), ...$found->pluck('decided_for')->all(), ...$found->pluck('payment.paid_by')->all()])->pluck('name', 'id');
        // A deputy with the person they stood in for (S-1844).
        $approvers = $found->mapWithKeys(fn (Expense $e): array => [$e->id => $e->decided_for === null ? $names->get($e->decided_by ?? '') : __('expenses:approvals.by_for', ['by' => $text($names->get($e->decided_by ?? '')), 'for' => $text($names->get($e->decided_for))], $locale)]);
        $zone = app(TenantContext::class)->current()->timezone;
        // The decimals are made from the minor units with the digits of the currency (brick/money), never by dividing.
        $decimal = fn (mixed $minor, mixed $currency): string => is_int($minor) && is_string($currency) ? Amount::decimal($minor, $currency) : '';

        return TextTable::response($payment === 'open' ? 'expenses-open' : "expenses-{$month}", $format, $head, array_map(function (array $r) use ($text, $decimal, $approvedAt, $approvers, $payers, $names, $zone, $locale): array {
            $id = $text($r['id']);
            $approved = $approvedAt->get($id);

            return [
                $text($r['id']), $text($r['spent_on']), $text($r['person'] ?? ''), $text($r['project']), __('expenses:type.'.$text($r['type']), [], $locale), $text($r['description']), $text($r['quantity']), $text($r['unit_rate']),
                $text($r['amount_minor']), $decimal($r['amount_minor'], $r['currency']), $text($r['tax_minor']), $decimal($r['tax_minor'], $r['currency']), $text($r['currency']), __($r['receipt'] === true ? 'expenses:export.yes' : 'expenses:export.no', [], $locale),
                $text($approvers->get($id)), $approved === null ? '' : $approved->clone()->setTimezone($zone)->format('Y-m-d H:i P'),
                __($r['paid_back_on'] === null ? 'expenses:payment.open' : 'expenses:payment.paid', [], $locale), $text($r['paid_back_on']), $text($names->get($payers->get($id) ?? '')), $text($r['paid_reference']),
            ];
        }, self::rows($found, $projects, true)));
    }

    /** "open" or "paid" as asked for; anything else shows all. */
    public static function payment(Request $request): ?string
    {
        $payment = $request->query('payment');

        return $payment === 'open' || $payment === 'paid' ? $payment : null;
    }

    /** @return array<string, string> the person and the project a list is narrowed to (S-1852) */
    public static function only(Request $request): array
    {
        $request->validate(['user_id' => ['nullable', 'ulid'], 'project_id' => ['nullable', 'ulid']]);
        $only = [];
        foreach (['user_id', 'project_id'] as $name) {
            if ($request->filled($name)) {
                $only[$name] = strtolower($request->string($name)->toString());
            }
        }

        return $only;
    }

    /**
     * @param  Builder<Expense>  $query
     * @param  array<string, string>  $only
     * @return Builder<Expense>
     */
    private static function narrowed(Builder $query, array $only): Builder
    {
        return $query->when($only['user_id'] ?? null, fn (Builder $q, string $id) => $q->where('user_id', $id))->when($only['project_id'] ?? null, fn (Builder $q, string $id) => $q->where('project_id', $id));
    }

    /**
     * The waiting expenses; of a month only when nothing else is shown and a month is asked for.
     *
     * @param  array<string, string>  $only
     * @return Builder<Expense>
     */
    private static function waitingIn(User $user, Expenses $expenses, array $only): Builder
    {
        $query = self::narrowed($expenses->waitingFor($user), $only);
        $month = ($only['state'] ?? '') === 'waiting' ? MovingMonth::of($only['month'] ?? null, $expenses->today()) : null;

        return $month === null ? $query : $query->whereDate('spent_on', '>=', "{$month}-01")->whereDate('spent_on', '<=', self::lastDay($month));
    }

    /** @param array<string, string> $address how many expenses a saved view shows */
    public static function counted(User $user, Expenses $expenses, array $address): int
    {
        if (($address['state'] ?? '') === 'waiting') {
            return self::waitingIn($user, $expenses, $address)->count();
        }
        $today = $expenses->today();
        // Without a choice the page shows both.
        $waiting = isset($address['payment']) ? 0 : self::waitingIn($user, $expenses, $address)->count();

        return $waiting + self::narrowed(self::approvedIn($user, $expenses, MovingMonth::of($address['month'] ?? null, $today) ?? substr($today, 0, 7), $address['payment'] ?? null), $address)->reorder()->count();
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
        // No more decimals than the currency has: "1.500" is no one and a half.
        $currency = $request->input('currency');
        $currency = is_string($currency) && $currency !== '' ? strtoupper($currency) : app(TenantContext::class)->current()->base_currency;
        $number = 'regex:'.Amount::pattern(Amount::isCurrency($currency) ? $currency : null);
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
        return MovingMonth::of($request->query('month'), $expenses->today()) ?? substr($expenses->today(), 0, 7);
    }

    /** @return list<array<string, mixed>> */
    public static function own(User $user, string $month, ProjectDirectory $projects): array
    {
        return self::rows(self::inMonth(Expense::query()->where('user_id', $user->id), $month)->get(), $projects, false);
    }

    /**
     * @param  array<string, string>  $only
     * @return list<array<string, mixed>>
     */
    public static function waiting(User $user, Expenses $expenses, ProjectDirectory $projects, array $only = []): array
    {
        $rows = self::waitingIn($user, $expenses, $only)->orderBy('user_id')->orderBy('spent_on')->orderBy('id')->limit(self::LIMIT)->get();
        $for = $expenses->decidesFor($user, $rows);

        return array_map(fn (array $row): array => [...$row, 'for' => ($for[is_string($row['id']) ? $row['id'] : ''] ?? null)?->name], self::rows($rows, $projects, true));
    }

    /**
     * @param  array<string, string>  $only
     * @return list<array<string, mixed>> approved expenses of a month and the invoice that holds them
     */
    private static function decided(User $user, string $month, ?string $payment, Expenses $expenses, ProjectDirectory $projects, BilledExpenses $billed, array $only): array
    {
        $rows = self::approved($user, $month, $payment, $expenses, $projects, $only);
        $invoices = $billed->invoices(array_map(fn (array $r): string => is_string($r['id']) ? $r['id'] : '', $rows));
        $link = $user->can('invoices.view');

        return array_map(function (array $r) use ($invoices, $link): array {
            $invoice = is_string($r['id']) ? ($invoices[$r['id']] ?? null) : null;

            return [...$r, 'invoice' => $invoice === null ? null : ['number' => $invoice['number'], 'href' => $link ? route('invoices.show', $invoice['id'], absolute: false) : null]];
        }, $rows);
    }

    /**
     * @param  array<string, string>  $only
     * @return list<array<string, mixed>> approved expenses of a month, all, the open ones or the paid back ones
     */
    public static function approved(User $user, string $month, ?string $payment, Expenses $expenses, ProjectDirectory $projects, array $only = []): array
    {
        return self::rows(self::narrowed(self::approvedIn($user, $expenses, $month, $payment), $only)->limit(self::LIMIT)->get(), $projects, true);
    }

    /**
     * What is open is every approved expense not paid back yet, from whatever month: it still has to be paid. What is paid back
     * belongs to the month it was paid back in, what is not filtered to the month it was spent in.
     *
     * @return Builder<Expense>
     */
    private static function approvedIn(User $user, Expenses $expenses, string $month, ?string $payment): Builder
    {
        $approved = $expenses->decidableBy($user)->where('status', 'approved');
        if ($payment === 'open') {
            return $approved->whereDoesntHave('payment')->orderBy('spent_on')->orderBy('id');
        }
        if ($payment === 'paid') {
            return $approved->whereHas('payment', fn (Builder $q) => $q->whereDate('paid_back_on', '>=', "{$month}-01")->whereDate('paid_back_on', '<=', self::lastDay($month)))->orderBy('spent_on')->orderBy('id');
        }

        return self::inMonth($approved, $month);
    }

    private static function lastDay(string $month): string
    {
        return (string) CarbonImmutable::createFromFormat('!Y-m-d', "{$month}-01", 'UTC')?->endOfMonth()->toDateString();
    }

    /**
     * @param  Builder<Expense>  $query
     * @return Builder<Expense>
     */
    private static function inMonth(Builder $query, string $month): Builder
    {
        return $query->whereDate('spent_on', '>=', "{$month}-01")->whereDate('spent_on', '<=', self::lastDay($month))->orderBy('spent_on')->orderBy('id');
    }

    /**
     * @param  Collection<int, Expense>  $expenses
     * @return list<array<string, mixed>>
     */
    private static function rows(Collection $expenses, ProjectDirectory $projects, bool $people): array
    {
        $expenses->loadMissing($people ? ['payment', 'undonePayments'] : ['payment']);
        $undone = $people ? $expenses->flatMap(fn (Expense $e): Collection => $e->undonePayments) : collect();
        $names = User::query()->whereIn('id', [...($people ? $expenses->pluck('user_id') : []), ...$undone->pluck('paid_by'), ...$undone->pluck('undone_by'), ...$expenses->pluck('decided_by'), ...$expenses->pluck('decided_for')])->get()->keyBy('id');
        $of = $projects->projects(array_values($expenses->map(fn (Expense $e): string => $e->project_id)->unique()->all()));

        return array_values($expenses->map(fn (Expense $e): array => [
            ...$e->only(['id', 'project_id', 'type', 'description', 'quantity', 'rate_id', 'unit_rate', 'amount_minor', 'tax_minor', 'currency', 'rebillable', 'status', 'reject_reason']),
            'spent_on' => $e->spent_on->toDateString(), 'project' => $of[$e->project_id]['name'] ?? '', 'receipt' => $e->receipt_id !== null, 'paid_back_on' => $e->payment?->paid_back_on->toDateString(), 'paid_reference' => $e->payment?->reference,
            // Who approved it, and whose deputy that was; also for the person (S-1844).
            'decided' => $e->status !== 'approved' || $e->decided_by === null ? null : ['by' => $names->get($e->decided_by)->name ?? '', 'for' => $names->get($e->decided_for ?? '')?->name],
            ...(! $people ? [] : [
                'person' => $names->get($e->user_id)->name ?? '',
                // Payments taken back stay visible to who decides on the expense (S-1832); they count nowhere.
                'undone_payments' => array_values($e->undonePayments->map(fn (UndoneExpensePayment $p): array => [
                    'paid_back_on' => $p->paid_back_on->toDateString(), 'reference' => $p->reference, 'paid_by' => $names->get($p->paid_by)->name ?? '',
                    'undone_at' => $p->undone_at->toIso8601String(), 'undone_by' => $names->get($p->undone_by)->name ?? '', 'reason' => $p->reason,
                ])->all()),
            ]),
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
        return ['own' => $user->can('expenses.view'), 'approve' => app(Expenses::class)->decides($user), 'manage' => $user->can('expenses.types.manage')];
    }

    /** @return array{month: string, previous: string, next: string} */
    private static function around(string $month): array
    {
        $first = CarbonImmutable::parse("{$month}-01", 'UTC');

        return ['month' => $month, 'previous' => $first->subMonth()->format('Y-m'), 'next' => $first->addMonth()->format('Y-m')];
    }
}

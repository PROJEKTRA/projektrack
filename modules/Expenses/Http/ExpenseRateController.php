<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpenseRate;
use Modules\Expenses\Domain\Expenses;

/**
 * Rates for mileage and per diems. A rate is never changed, only ended.
 */
class ExpenseRateController extends Controller
{
    public function index(Request $request, Expenses $expenses, TenantContext $tenant): Response
    {
        return Inertia::render('Expenses::Rates', [
            'rates' => self::all(),
            'types' => Expense::RATED,
            'currency' => $tenant->current()->base_currency,
            'today' => $expenses->today(),
            'tabs' => ExpenseController::tabs($this->currentUser($request)),
        ]);
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        self::add($request, $this->currentUser($request), $audit);

        return to_route('expenses.rates.index');
    }

    public function end(Request $request, string $expense_rate, AuditLog $audit): RedirectResponse
    {
        self::stop($request, $expense_rate, $this->currentUser($request), $audit);

        return to_route('expenses.rates.index');
    }

    public function destroy(Request $request, string $expense_rate, AuditLog $audit): RedirectResponse
    {
        self::delete($expense_rate, $this->currentUser($request), $audit);

        return to_route('expenses.rates.index');
    }

    /** A rate entered by mistake; one an expense was counted at stays. */
    public static function delete(string $id, User $user, AuditLog $audit): void
    {
        DB::transaction(function () use ($id, $user, $audit): void {
            $rate = ExpenseRate::query()->lockForUpdate()->findOrFail($id);
            if (Expense::query()->where('rate_id', $rate->id)->exists()) {
                throw ValidationException::withMessages(['rate' => __('expenses:errors.rate_used')]);
            }
            $audit->record('expenses.rate.deleted', $rate, ['type' => $rate->type, 'name' => $rate->name, 'rate' => $rate->rate, 'currency' => $rate->currency], $user);
            $rate->delete();
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return array_values(ExpenseRate::query()->orderBy('type')->orderBy('name')->orderByDesc('valid_from')->orderBy('id')->limit(500)->get()->map(ExpenseController::rate(...))->all());
    }

    public static function add(Request $request, User $user, AuditLog $audit): ExpenseRate
    {
        $request->merge(['currency' => mb_strtoupper($request->string('currency')->toString())]);
        $request->validate([
            'type' => ['required', Rule::in(Expense::RATED)], 'name' => ['required', 'string', 'max:120'], 'rate' => ['required', 'string', 'regex:/^\d{1,6}([.,]\d{1,4})?\z/', 'regex:/[1-9]/'],
            'currency' => ['required', 'string', 'size:3', fn (string $a, mixed $v, Closure $fail) => Amount::isCurrency(is_string($v) ? $v : '') || $fail(__('expenses:errors.currency'))], 'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01'],
        ]);
        $rate = ExpenseRate::query()->create(['type' => $request->string('type')->toString(), 'name' => $request->string('name')->toString(), 'currency' => $request->string('currency')->toString(), 'valid_from' => $request->string('valid_from')->toString(), 'rate' => str_replace(',', '.', $request->string('rate')->toString())]);
        $audit->record('expenses.rate.created', $rate, ['type' => $rate->type, 'name' => $rate->name, 'rate' => $rate->rate, 'currency' => $rate->currency], $user);

        return $rate;
    }

    public static function stop(Request $request, string $id, User $user, AuditLog $audit): ExpenseRate
    {
        $rate = ExpenseRate::query()->findOrFail($id);
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$rate->valid_from->toDateString()]]);
        $rate->update(['valid_to' => $request->string('valid_to')->toString()]);
        $audit->record('expenses.rate.ended', $rate, ['name' => $rate->name, 'valid_to' => $rate->valid_to?->toDateString()], $user);

        return $rate;
    }
}

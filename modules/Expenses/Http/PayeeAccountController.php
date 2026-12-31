<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Expenses\Domain\PayeeAccounts;

/** The account a person gets approved expenses paid back to (S-1730). The IBAN is never shown again, only its last four characters. */
class PayeeAccountController extends Controller
{
    private const array STATE = ['type' => 'object', 'required' => ['account'], 'properties' => ['account' => ['type' => ['string', 'null'], 'description' => 'Masked: only the last four characters.']]];

    public function show(Request $request, PayeeAccounts $accounts): Response
    {
        $user = $this->currentUser($request);
        abort_unless($user->can('expenses.submit'), 403);

        return Inertia::render('Expenses::PayeeAccount', ['account' => $accounts->masked($user), 'tabs' => ExpenseController::tabs($user)]);
    }

    public function save(Request $request, PayeeAccounts $accounts): RedirectResponse
    {
        $request->validate(['holder' => ['required', 'string', 'max:70'], 'iban' => ['required', 'string', 'max:42']]);
        $user = $this->currentUser($request);
        $accounts->set($user, $request->string('holder')->toString(), $request->string('iban')->toString(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:payee.saved')]);

        return to_route('expenses.payee.show');
    }

    public function forget(Request $request, PayeeAccounts $accounts): RedirectResponse
    {
        $user = $this->currentUser($request);
        $accounts->forget($user, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('expenses:payee.removed')]);

        return to_route('expenses.payee.show');
    }

    #[ApiOperation(summary: 'Set the account to which approved expenses of the token user are paid back; with "user_id" the account of another person, for whoever may pay back. The IBAN is never returned.', scope: 'expenses:write', permission: 'expenses.submit', response: self::STATE, request: ['type' => 'object', 'required' => ['holder', 'iban'], 'properties' => ['holder' => ['type' => 'string', 'maxLength' => 70], 'iban' => ['type' => 'string'], 'user_id' => ['type' => 'string']]], tag: 'expenses')]
    public function apiSave(Request $request, PayeeAccounts $accounts): JsonResponse
    {
        $request->validate(['holder' => ['required', 'string', 'max:70'], 'iban' => ['required', 'string', 'max:42'], 'user_id' => ['nullable', 'string', 'size:26']]);
        $by = $this->currentUser($request);
        $target = $request->filled('user_id') ? User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service'])->findOrFail($request->string('user_id')->toString()) : $by;
        $accounts->set($target, $request->string('holder')->toString(), $request->string('iban')->toString(), $by);

        return response()->json(['account' => $accounts->masked($target)]);
    }

    #[ApiOperation(summary: 'Take out the own account for money paid back.', scope: 'expenses:write', permission: 'expenses.submit', response: self::STATE, tag: 'expenses')]
    public function apiForget(Request $request, PayeeAccounts $accounts): JsonResponse
    {
        $user = $this->currentUser($request);
        $accounts->forget($user, $user);

        return response()->json(['account' => null]);
    }
}

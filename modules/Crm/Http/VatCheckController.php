<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\VatIdValidation;
use Modules\Crm\Domain\VatRegister;

/** The check of a VAT number at a public register, and its proof (S-1799). */
class VatCheckController extends Controller
{
    private const array CHECK = ['type' => 'object', 'properties' => [
        'id' => ['type' => 'string'], 'vat_id' => ['type' => 'string'], 'own_vat_id' => ['type' => ['string', 'null']], 'register' => ['type' => 'string', 'enum' => ['vies', 'bzst']], 'qualified' => ['type' => 'boolean', 'description' => 'Name and address were asked as well.'],
        'valid' => ['type' => 'boolean'], 'about' => ['type' => 'object', 'description' => 'Name and address of the client at that moment.'], 'told' => ['type' => 'object', 'description' => '"matches" by field (match, differs, not_asked, not_told), or the "name" and "address" the register has; "valid_from" and "valid_to" where it names days; "special" where the German office asks to be contacted.'],
        'reference' => ['type' => ['string', 'null']], 'checked_at' => ['type' => 'string', 'format' => 'date-time'], 'checked_by' => ['type' => ['string', 'null']], 'answer' => ['type' => 'string', 'description' => 'As it came.'], 'answer_hash' => ['type' => 'string', 'description' => 'SHA-256 of the answer.'],
    ]];

    public function store(Request $request, string $company, VatRegister $register): RedirectResponse
    {
        $outcome = $register->check(Company::query()->findOrFail($company), $this->currentUser($request));
        Inertia::flash('toast', ['type' => match ($outcome) {
            'valid' => 'success', 'invalid', 'limited' => 'error', default => 'warning'
        }, 'message' => __("crm:vat_check.outcome.{$outcome}")]);

        return to_route('crm.companies.show', $company);
    }

    #[ApiOperation(summary: 'The kept answers of the public registers about the VAT number of a client, the last one first; "state" says what counts for the number, name and address of today. A check itself is started only by a person on the page of the client.', scope: 'crm:read', permission: 'crm.view', response: ['type' => 'object', 'properties' => ['state' => ['type' => 'string', 'enum' => ['valid', 'differs', 'invalid', 'unchecked'], 'description' => '"differs": valid, but the register knows it by another name.'], 'data' => ['type' => 'array', 'items' => self::CHECK]]], tag: 'crm')]
    public function apiIndex(string $company, VatRegister $register): JsonResponse
    {
        $model = Company::query()->findOrFail($company);

        return response()->json(['state' => self::state($register->current($model)), 'data' => self::rows($model)]);
    }

    /** @return array{enabled: bool, state: string, old: bool, register: string|null, qualified: bool, checks: list<array<string, mixed>>}|null for the page of a client; null when there is nothing to check or to show */
    public static function of(Company $company, VatRegister $register): ?array
    {
        $question = $register->question($company);
        $rows = self::rows($company);
        $enabled = $question !== null && $register->enabled();
        if (! $enabled && $rows === []) {
            return null;
        }
        $current = $register->current($company);

        return ['enabled' => $enabled, 'state' => self::state($current), 'old' => $current !== null && VatRegister::old($current), 'register' => $question['register'] ?? null, 'qualified' => $question['qualified'] ?? false, 'checks' => $rows];
    }

    private static function state(?VatIdValidation $current): string
    {
        return match ($current?->valid) {
            true => $current->nameDiffers() ? 'differs' : 'valid', false => 'invalid', default => 'unchecked'
        };
    }

    /** @return list<array<string, mixed>> */
    private static function rows(Company $company): array
    {
        $checks = VatIdValidation::query()->where('company_id', $company->id)->orderByDesc('checked_at')->orderByDesc('id')->limit(50)->get();
        $names = User::query()->whereIn('id', $checks->pluck('checked_by')->filter()->unique())->pluck('name', 'id');

        return array_values($checks->map(fn (VatIdValidation $c): array => [
            ...$c->only(['id', 'vat_id', 'own_vat_id', 'register', 'qualified', 'valid', 'about', 'reference', 'answer', 'answer_hash']),
            'told' => (object) $c->told, 'checked_at' => $c->checked_at->toIso8601String(), 'checked_by' => $names->get((string) $c->checked_by),
        ])->all());
    }
}

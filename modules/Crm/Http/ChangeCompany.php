<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\VatId;

/**
 * A customer who is said to be new and is there already (S-1864): what is stored
 * stays, unless the person takes the other value. Never offered by itself.
 */
final class ChangeCompany implements Action
{
    /** Where the values stand in the form: the address and the tax data. */
    private const array FIELDS = ['street' => 'address.line1', 'postal_code' => 'address.postal_code', 'city' => 'address.city', 'vat_id' => 'tax.vat_id', 'tax_number' => 'tax.tax_number'];

    private const array LABELS = ['street' => 'line1', 'postal_code' => 'postal_code', 'city' => 'city', 'vat_id' => 'vat_id', 'tax_number' => 'tax_number'];

    public function __construct(private readonly CompanyInput $input, private readonly Companies $companies, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'change_company';
    }

    public function module(): string
    {
        return 'crm';
    }

    /** Empty: a model is never told of it. */
    public function shape(): string
    {
        return '';
    }

    public function takes(): array
    {
        return [];
    }

    public function scopes(): array
    {
        return ['crm:read', 'crm:write'];
    }

    public function may(User $user): bool
    {
        return $user->can('crm.view') && $user->can('crm.manage') && $user->can('crm.tax_profile.manage');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        throw new Refused('cannot');
    }

    /** The one with the same VAT number, or the same name in the same town. Two such are for a person to tell apart. */
    public function find(Given $given): ?Company
    {
        $active = fn () => Company::query()->where('status', 'active')->orderBy('id')->limit(2);
        $vat = VatId::normalize($given->text('vat_id') ?? '');
        $found = $vat === '' ? [] : $active()->whereHas('taxProfiles', fn ($q) => $q->where('vat_id', $vat))->get()->all();
        $name = $given->text('name');
        $city = $given->text('city');
        if ($found === [] && $name !== null && $city !== null) {
            $found = $active()->where(fn ($q) => $q->where('name', $name)->orWhere('legal_name', $name))
                ->whereIn('id', DB::table('addresses')->where('tenant_id', $this->tenant->id())->where('owner_type', 'company')->where('city', $city)->select('owner_id'))->get()->all();
        }

        return count($found) === 1 ? $found[0] : null;
    }

    public function step(Company $company, Given $given, User $user): Step
    {
        $now = $this->companies->describe($company);
        $fields = [Field::choice('company', 'crm:assistant.there', [['value' => $company->id, 'text' => "{$company->number} {$company->name}"]])];
        foreach (self::FIELDS as $key => $path) {
            $said = $given->text($key);
            $kept = Arr::get($now, $path);
            $kept = is_string($kept) ? $kept : '';
            if ($said === null || self::same($said, $kept)) {
                continue;
            }
            $fields[] = Field::choice($path, 'crm:field.'.self::LABELS[$key], [
                ...($kept === '' ? [] : [['value' => $kept, 'text' => (string) __('crm:assistant.keep', ['value' => $kept])]]),
                ['value' => $said, 'text' => (string) __('crm:assistant.take', ['value' => $said])],
            ], $kept !== '', $kept === '' ? null : $kept)->from($given, $key);
        }

        return new Step($fields, $company->name, 'company', (string) __(count($fields) === 1 ? 'crm:assistant.there_same' : 'crm:assistant.there_differs'), 'change_company', $company->id);
    }

    public function run(User $user, array $values): Done
    {
        $id = is_string($values['company'] ?? null) ? strtolower($values['company']) : '';
        $company = Company::query()->findOrFail($id);
        $done = new Done($company->id, "{$company->number} {$company->name}", route('crm.companies.show', $company->id, false));
        $now = $this->companies->describe($company);
        $changed = [];
        foreach (self::FIELDS as $path) {
            $value = $values[$path] ?? null;
            if ($value !== null && ! (is_string($value) && self::same($value, is_string($kept = Arr::get($now, $path)) ? $kept : ''))) {
                $changed[$path] = $value;
            }
        }
        if ($changed === []) {
            return $done;
        }
        $data = Arr::only($now, ['name', 'legal_name', 'kind', 'document_locale', 'currency', 'payment_days', 'einvoice_format', 'leitweg_id']);
        foreach (['address', 'tax'] as $part) {
            if (array_any(array_keys($changed), fn (string $path): bool => str_starts_with($path, "{$part}."))) {
                $data[$part] = Arr::get($now, $part) ?? ['country_code' => Arr::get($now, 'address.country_code') ?? Arr::get($now, 'tax.country_code')];
            }
        }
        foreach ($changed as $path => $value) {
            Arr::set($data, $path, $value);
        }
        $this->companies->update($company, $this->input->validate($data, $user, false, $company->currency, $company->document_locale), $user);

        return $done;
    }

    private static function same(string $one, string $other): bool
    {
        $plain = fn (string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));

        return $plain($one) === $plain($other);
    }
}

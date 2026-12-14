<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Audit\AuditLog;
use App\I18n\Countries;
use App\I18n\Locales;
use App\I18n\Strings;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\ProspectHold;

/**
 * A person or company that asked for a quote and is no customer yet: entered
 * with little, turned into a customer when they order, and erased after a time
 * when they do not (GS-01, GS-02).
 */
final class Prospects
{
    /** Days between the notice and the end. */
    private const int NOTICE_DAYS = 30;

    public function __construct(
        private readonly Companies $companies,
        private readonly TenantContext $tenant,
        private readonly Locales $locales,
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly Strings $strings,
    ) {}

    /** @param array<array-key, mixed> $input name, email, country_code, business, vat_id, contact_name, line1, postal_code, city, document_locale */
    public function start(array $input, User $actor): Company
    {
        if (is_string($input['country_code'] ?? null)) {
            $input['country_code'] = strtoupper(trim($input['country_code']));
        }
        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }
        if (is_string($input['vat_id'] ?? null)) {
            $input['vat_id'] = VatId::normalize($input['vat_id']) ?: null;
        }
        /** @var array{name: string, email: string, country_code: string, business: bool|int|string, vat_id?: string|null, contact_name?: string|null, line1: string, postal_code?: string|null, city: string, document_locale?: string|null} $data */
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:191'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'country_code' => ['required', 'string', Rule::in(Countries::CODES)],
            'business' => ['required', 'boolean'],
            'vat_id' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:191'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:120'],
            'document_locale' => ['nullable', 'string', Rule::in($this->locales->available())],
        ])->validate();

        $home = $this->tenant->current();
        $country = $data['country_code'];
        $vatId = (bool) $data['business'] ? ($data['vat_id'] ?? null) : null;
        $status = match (true) {
            ! $data['business'] => 'private',
            $country === $home->country_code => 'domestic',
            in_array($country, VatId::euCountries(), true) => 'eu_business',
            default => 'non_eu_business',
        };
        // The same rules as for a customer (CompanyInput), so the tax of the quote is right.
        if ($status === 'eu_business' && $vatId === null) {
            throw ValidationException::withMessages(['vat_id' => __('crm:errors.vat_id_required')]);
        }
        if ($vatId !== null && ! VatId::isValid($vatId, $country)) {
            throw ValidationException::withMessages(['vat_id' => __('crm:errors.vat_id_format')]);
        }

        return DB::transaction(function () use ($data, $actor, $home, $country, $vatId, $status): Company {
            // One entry at a time per tenant, so two people cannot add the same.
            Tenant::query()->whereKey($home->id)->lockForUpdate()->first();
            $this->refuseKnown($data['email'], $vatId);
            $company = $this->companies->create([
                'company' => [
                    'name' => $data['name'], 'kind' => 'prospect', 'currency' => $home->base_currency,
                    'document_locale' => $data['document_locale'] ?? $home->default_locale, 'payment_days' => 14, 'einvoice_format' => 'pdf',
                ],
                'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId],
                'address' => ['line1' => $data['line1'], 'postal_code' => $data['postal_code'] ?? null, 'city' => $data['city'], 'country_code' => $country],
                'contacts' => [['last_name' => mb_substr($data['contact_name'] ?? $data['name'], 0, 120), 'email' => $data['email'], 'invoice_recipient' => true]],
            ], $actor);
            $company->forceFill(['prospect_activity_on' => $this->today()->toDateString()])->save();

            return $company;
        }, 3);
    }

    private function refuseKnown(string $email, ?string $vatId): void
    {
        $known = Contact::query()->where('email_normalized', $email)->value('company_id')
            ?? ($vatId === null ? null : CompanyTaxProfile::query()->where('vat_id', $vatId)->value('company_id'));
        if (is_string($known)) {
            $name = Company::query()->whereKey($known)->value('name');
            throw ValidationException::withMessages(['email' => __('crm:errors.prospect_known', ['name' => is_string($name) ? $name : ''])]);
        }
    }

    /** A quote was sent or decided: the time starts again. */
    public function touch(string $companyId): void
    {
        $company = Company::query()->find($companyId);
        if ($company !== null && $company->kind === 'prospect' && $company->prospect_activity_on !== null) {
            $company->forceFill(['prospect_activity_on' => $this->today()->toDateString(), 'prospect_notified_on' => null])->save();
        }
    }

    /** They ordered: the same record, now a customer. */
    public function convert(string $companyId, ?User $actor): void
    {
        $company = Company::query()->find($companyId);
        if ($company === null || $company->kind !== 'prospect') {
            return;
        }
        $company->forceFill(['kind' => 'customer', 'prospect_activity_on' => null, 'prospect_keep_until' => null, 'prospect_notified_on' => null])->save();
        $this->audit->record('crm.prospect.converted', $company, ['number' => $company->number], $actor);
    }

    /** The day on which the data of a prospect goes; null for records that are never erased. */
    public function endsOn(Company $company): ?CarbonImmutable
    {
        if ($company->kind !== 'prospect' || $company->prospect_activity_on === null) {
            return null;
        }
        $end = CarbonImmutable::parse($company->prospect_activity_on->toDateString(), 'UTC')->addMonthsNoOverflow($this->months());
        $keep = $company->prospect_keep_until === null ? null : CarbonImmutable::parse($company->prospect_keep_until->toDateString(), 'UTC');

        return $keep !== null && $keep->greaterThan($end) ? $keep : $end;
    }

    public function keep(Company $company, User $actor): void
    {
        abort_if($this->endsOn($company) === null, 404);
        $company->forceFill(['prospect_keep_until' => $this->today()->addMonthsNoOverflow($this->months())->toDateString(), 'prospect_notified_on' => null])->save();
        $this->audit->record('crm.prospect.kept', $company, ['number' => $company->number], $actor);
    }

    /**
     * Contacts, addresses, tax data and the name go. The record stays, because
     * quotes refer to it; what was sealed with a quote is not changed.
     */
    public function erase(Company $company, ?User $actor): void
    {
        abort_if($company->kind !== 'prospect' || $company->status === 'archived', 404);
        if ($this->held([$company->id]) !== []) {
            throw ValidationException::withMessages(['company' => __('crm:errors.prospect_held')]);
        }
        DB::transaction(function () use ($company, $actor): void {
            $logo = $company->logo_file_id;
            $sites = $company->sites()->pluck('id')->all();
            Address::query()->where('owner_type', 'company')->where('owner_id', $company->id)->delete();
            Address::query()->where('owner_type', 'site')->whereIn('owner_id', $sites)->delete();
            $company->sites()->delete();
            $company->contacts()->delete();
            $company->taxProfiles()->delete();
            $name = $this->strings->get('crm:prospect.erased_name', ['number' => $company->number], $this->tenant->current()->default_locale);
            $company->forceFill(['name' => $name, 'legal_name' => null, 'leitweg_id' => null, 'logo_file_id' => null, 'status' => 'archived', 'prospect_activity_on' => null, 'prospect_keep_until' => null, 'prospect_notified_on' => null])->save();
            if ($logo !== null) {
                StoredFile::query()->find($logo)?->delete();
            }
            $this->audit->record('crm.prospect.erased', $company, ['number' => $company->number], $actor);
        }, 3);
    }

    /**
     * The daily run: tells about prospects whose time ends soon and erases
     * those that were told about.
     *
     * @return array{notified: list<Company>, erased: int}
     */
    public function due(): array
    {
        $today = $this->today();
        $notified = [];
        $erased = 0;
        $open = Company::query()->where('kind', 'prospect')->where('status', 'active')->whereNotNull('prospect_activity_on')->orderBy('id')->get();
        $held = array_flip($this->held(array_values($open->map(fn (Company $c): string => $c->id)->all())));
        foreach ($open as $company) {
            $end = $this->endsOn($company);
            if ($end === null || isset($held[$company->id]) || $today->lessThan($end->subDays(self::NOTICE_DAYS))) {
                continue;
            }
            $told = $company->prospect_notified_on?->toDateString();
            if ($told === null) {
                $company->forceFill(['prospect_notified_on' => $today->toDateString()])->save();
                $notified[] = $company;
            } elseif ($today->greaterThanOrEqualTo($end) && $told <= $today->subDays(7)->toDateString()) {
                // Also when the run stood still, a week lies between notice and end.
                $this->erase($company, null);
                $erased++;
            }
        }

        return ['notified' => $notified, 'erased' => $erased];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function held(array $ids): array
    {
        $held = [];
        foreach (app()->tagged(ProspectHold::TAG) as $hold) {
            /** @var ProspectHold $hold */
            $held = [...$held, ...$hold->held($ids, $this->today()->toDateString())];
        }

        return array_values(array_unique($held));
    }

    private function months(): int
    {
        $months = $this->settings->get('crm.prospect_retention_months');

        return is_int($months) ? $months : 12;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC');
    }
}

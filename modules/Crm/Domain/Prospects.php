<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Audit\AuditLog;
use App\Domain\Tax\TaxEngine;
use App\Files\FileStore;
use App\I18n\Countries;
use App\I18n\Locales;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\I18n\UsStates;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\ProspectErased;
use Modules\Crm\Contracts\ProspectHold;
use Throwable;

/**
 * A person or company that asked for a quote and is no customer yet: entered
 * with little, turned into a customer when they order, and erased after a time
 * when they do not (GS-01, GS-02).
 */
final class Prospects
{
    /** Days between the notice and the end. */
    private const int NOTICE_DAYS = 30;

    /** Days that lie at least between the notice and the erasure. */
    private const int WARNING_DAYS = 7;

    public function __construct(
        private readonly Companies $companies,
        private readonly TenantContext $tenant,
        private readonly Locales $locales,
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly Strings $strings,
        private readonly FileStore $files,
    ) {}

    /** @param array<array-key, mixed> $input name, email, country_code, business, vat_id, contact_name, line1, region, postal_code, city, document_locale */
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
        $code = is_string($input['country_code'] ?? null) ? $input['country_code'] : '';
        $us = $code === 'US';
        /** @var array{name: string, email: string, country_code: string, business: bool|int|string, vat_id?: string|null, contact_name?: string|null, line1: string, region?: string|null, postal_code?: string|null, city: string, document_locale?: string|null} $data */
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:191'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'country_code' => ['required', 'string', Rule::in(Countries::CODES)],
            'business' => ['required', 'boolean'],
            'vat_id' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:191'],
            // The sales tax depends on state and ZIP; an invoice on the postal code.
            'region' => [Rule::requiredIf($us), 'nullable', 'string', 'max:120', function (string $attribute, mixed $value, \Closure $fail) use ($us): void {
                if ($us && UsStates::code(is_string($value) ? $value : null) === null) {
                    $fail(__('crm:errors.us_state'));
                }
            }],
            'postal_code' => [Rule::requiredIf($us || TaxEngine::needsPostalCode($code)), 'nullable', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:120'],
            'document_locale' => ['nullable', 'string', Rule::in($this->locales->reviewed())],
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
            $this->refuseKnown($data['email'], $vatId, $actor);
            $company = $this->companies->create([
                'company' => [
                    'name' => $data['name'], 'kind' => 'prospect', 'currency' => $home->base_currency,
                    'document_locale' => $data['document_locale'] ?? app(TenantLanguages::class)->official(), 'payment_days' => $this->settings->get('crm.payment_days'),
                    // German businesses get an e-invoice.
                    'einvoice_format' => $status === 'domestic' && $home->country_code === 'DE' ? 'zugferd' : 'pdf',
                ],
                'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId],
                'address' => ['line1' => $data['line1'], 'region' => $data['region'] ?? null, 'postal_code' => $data['postal_code'] ?? null, 'city' => $data['city'], 'country_code' => $country],
                'contacts' => [['last_name' => mb_substr($data['contact_name'] ?? $data['name'], 0, 120), 'email' => $data['email'], 'invoice_recipient' => true]],
            ], $actor);
            $company->forceFill(['prospect_activity_on' => $this->today()->toDateString()])->save();

            return $company;
        }, 3);
    }

    private function refuseKnown(string $email, ?string $vatId, User $actor): void
    {
        $known = Contact::query()->where('email_normalized', $email)->value('company_id')
            ?? ($vatId === null ? null : CompanyTaxProfile::query()->where('vat_id', $vatId)->value('company_id'));
        if (is_string($known)) {
            // Who may not see customers does not learn whose address this is.
            $name = $actor->can('crm.view') ? Company::query()->whereKey($known)->value('name') : null;
            throw ValidationException::withMessages(['email' => is_string($name) ? __('crm:errors.prospect_known', ['name' => $name]) : __('crm:errors.prospect_known_hidden')]);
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

    /** The day named to people: never earlier than the warning allows. */
    public function erasedOn(Company $company): ?CarbonImmutable
    {
        $end = $this->endsOn($company);
        if ($end === null) {
            return null;
        }
        $told = $company->prospect_notified_on === null ? $this->today() : CarbonImmutable::parse($company->prospect_notified_on->toDateString(), 'UTC');
        $earliest = $told->addDays(self::WARNING_DAYS);

        return $end->greaterThan($earliest) ? $end : $earliest;
    }

    public function keep(Company $company, User $actor): void
    {
        abort_if($this->endsOn($company) === null, 404);
        $company->forceFill(['prospect_keep_until' => $this->today()->addMonthsNoOverflow($this->months())->toDateString(), 'prospect_notified_on' => null])->save();
        $this->audit->record('crm.prospect.kept', $company, ['number' => $company->number], $actor);
    }

    /**
     * Contacts, addresses, tax data, certificates, files and the name go, and
     * other modules clear what they hold. The record stays, because quotes
     * refer to it; what was sealed with a quote is not changed.
     */
    public function erase(Company $company, ?User $actor): void
    {
        DB::transaction(function () use ($company, $actor): void {
            // Checked again under the lock: an order may have come in meanwhile.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            // Only what was written down through a quote is ever erased.
            abort_if($this->endsOn($company) === null, 404);
            if ($this->held([$company->id]) !== []) {
                throw ValidationException::withMessages(['company' => __('crm:errors.prospect_held')]);
            }
            $files = [$company->logo_file_id];
            foreach (ExemptionCertificate::query()->where('company_id', $company->id)->get() as $certificate) {
                $files[] = $certificate->file_id;
                $certificate->delete();
            }
            VatIdValidation::query()->where('company_id', $company->id)->delete();
            $sites = $company->sites()->pluck('id')->all();
            Address::query()->where('owner_type', 'company')->where('owner_id', $company->id)->delete();
            Address::query()->where('owner_type', 'site')->whereIn('owner_id', $sites)->delete();
            $company->sites()->delete();
            $emails = Lists::strings($company->contacts()->whereNotNull('email_normalized')->pluck('email_normalized'));
            $company->contacts()->delete();
            $company->taxProfiles()->delete();
            event(new ProspectErased($company->id, $actor, $emails));
            $name = $this->strings->get('crm:prospect.erased_name', ['number' => $company->number], $this->tenant->current()->default_locale);
            $company->forceFill(['name' => $name, 'legal_name' => null, 'leitweg_id' => null, 'logo_file_id' => null, 'status' => 'archived', 'prospect_erased_on' => $this->today()->toDateString(), 'prospect_activity_on' => null, 'prospect_keep_until' => null, 'prospect_notified_on' => null])->save();
            // Content only after the records are gone for good.
            DB::afterCommit(function () use ($files, $actor): void {
                foreach (StoredFile::query()->whereKey(array_values(array_filter($files)))->get() as $file) {
                    $this->files->delete($file, $actor);
                }
            });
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
        $open = Company::query()->where('kind', 'prospect')->whereNotNull('prospect_activity_on')->orderBy('id')->get();
        $held = array_flip($this->held(array_values($open->map(fn (Company $c): string => $c->id)->all())));
        foreach ($open as $company) {
            $end = $this->endsOn($company);
            if (isset($held[$company->id])) {
                // Something came up: before erasing, they are told again.
                if ($company->prospect_notified_on !== null) {
                    $company->forceFill(['prospect_notified_on' => null])->save();
                }

                continue;
            }
            if ($end === null || $today->lessThan($end->subDays(self::NOTICE_DAYS))) {
                continue;
            }
            $told = $company->prospect_notified_on?->toDateString();
            if ($told === null) {
                $company->forceFill(['prospect_notified_on' => $today->toDateString()])->save();
                $notified[] = $company;
            } elseif ($today->greaterThanOrEqualTo($end) && $told <= $today->subDays(self::WARNING_DAYS)->toDateString()) {
                // Also when the run stood still, a week lies between notice and end.
                // One that cannot go must not stop the others.
                try {
                    $this->erase($company, null);
                    $erased++;
                } catch (Throwable $e) {
                    report($e);
                }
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

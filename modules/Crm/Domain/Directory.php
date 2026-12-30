<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Audit\AuditLog;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Support\Contains;
use App\Support\Lists;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Modules\Crm\Contracts\CompanyDirectory;

final class Directory implements CompanyDirectory
{
    public function choices(): array
    {
        return array_values(Company::query()->where('status', 'active')->orderBy('name')->get()
            ->map(fn (Company $c): array => ['id' => $c->id, 'number' => $c->number, 'name' => $c->name])->all());
    }

    public function currencies(): array
    {
        $currencies = [];
        foreach (Company::query()->where('status', 'active')->get(['id', 'currency']) as $company) {
            $currencies[$company->id] = $company->currency;
        }

        return $currencies;
    }

    public function allNames(): array
    {
        return Lists::strings(Company::query()->pluck('name'));
    }

    public function billing(string $id, string $onDate): ?array
    {
        $c = Company::query()->find($id);
        if ($c === null) {
            return null;
        }
        $tax = $c->taxProfiles()->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $onDate))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $onDate))->first();
        $a = Address::query()->where('owner_type', 'company')->where('owner_id', $c->id)->first();

        return [
            'id' => $c->id, 'number' => $c->number, 'name' => $c->legal_name ?? $c->name, 'document_locale' => app(TenantLanguages::class)->official($c->document_locale), 'currency' => $c->currency, 'payment_days' => $c->payment_days, 'einvoice_format' => $c->einvoice_format, 'leitweg_id' => $c->leitweg_id, 'email' => $this->invoiceRecipients($c->id)[0] ?? null,
            'tax' => $tax === null ? null : ['tax_status' => $tax->tax_status, 'country_code' => $tax->country_code, 'vat_id' => $tax->vat_id, 'tax_number' => $tax->tax_number],
            'address' => $a === null ? null : ['line1' => $a->line1, 'line2' => $a->line2, 'postal_code' => $a->postal_code, 'city' => $a->city, 'region' => $a->region, 'country_code' => $a->country_code],
        ];
    }

    public function exemption(string $id, string $state, string $onDate): ?array
    {
        $certificate = ExemptionCertificate::query()->where('company_id', $id)->where(fn ($q) => $q->whereNull('state')->orWhere('state', $state))
            ->whereDate('valid_from', '<=', $onDate)->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $onDate))->orderBy('id')->first();

        return $certificate === null ? null : ['number' => $certificate->number, 'state' => $certificate->state];
    }

    public function invoiceChannel(string $id): string
    {
        $channel = Company::query()->whereKey($id)->value('delivery_channel');

        return is_string($channel) ? $channel : 'email';
    }

    public function byHand(array $ids): array
    {
        return Lists::strings(Company::query()->whereIn('id', $ids)->where('delivery_channel', '!=', 'email')->pluck('id'));
    }

    public function invoiceRecipients(string $id): array
    {
        return Lists::strings(Contact::query()->where('company_id', $id)->where('invoice_recipient', true)->whereNotNull('email_normalized')->orderBy('email_normalized')->pluck('email_normalized'));
    }

    public function contactAddresses(string $id, ?CarbonInterface $before = null): array
    {
        return Lists::strings(Contact::query()->where('company_id', $id)->whereNotNull('email_normalized')
            ->when($before !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('email_since')->orWhere('email_since', '<=', $before)))->orderBy('email_normalized')->distinct()->pluck('email_normalized'));
    }

    public function isActive(string $id): bool
    {
        return Company::query()->whereKey($id)->where('status', 'active')->exists();
    }

    public function startProspect(array $input, User $actor): string
    {
        return app(Prospects::class)->start($input, $actor)->id;
    }

    public function touchProspect(string $id): void
    {
        app(Prospects::class)->touch($id);
    }

    public function convertProspect(string $id, ?User $actor): void
    {
        app(Prospects::class)->convert($id, $actor);
    }

    public function find(string $vatId, string $name): ?string
    {
        $active = fn () => Company::query()->where('status', 'active')->orderBy('id')->limit(2);
        $vatId = VatId::normalize($vatId);
        $found = $vatId === '' ? [] : Lists::strings($active()->whereHas('taxProfiles', fn ($q) => $q->where('vat_id', $vatId))->pluck('id'));
        if ($found === [] && $name !== '') {
            $found = Lists::strings($active()->where(fn ($q) => $q->where('name', $name)->orWhere('legal_name', $name))->pluck('id'));
        }

        // Two with the same are for a person to tell apart.
        return count($found) === 1 ? $found[0] : null;
    }

    public function names(array $ids): array
    {
        $names = [];
        foreach (Company::query()->whereIn('id', Lists::strings($ids))->get() as $company) {
            $names[$company->id] = $company->name;
        }

        return $names;
    }

    public function owner(string $id): ?User
    {
        $owner = Company::query()->find($id)?->accountOwner;

        return $owner?->deactivated_at === null ? $owner : null;
    }

    public function isProspect(string $id): bool
    {
        return Company::query()->whereKey($id)->where('kind', 'prospect')->exists();
    }

    public function erased(string $id): bool
    {
        return Company::query()->whereKey($id)->whereNotNull('prospect_erased_on')->exists();
    }

    public function rememberContact(string $companyId, string $email, User $actor, string $name = ''): void
    {
        $company = Company::query()->findOrFail($companyId);
        $email = mb_strtolower(trim($email));
        if ($company->contacts()->where('email_normalized', $email)->exists()) {
            return;
        }
        [$first, $last] = str_contains($name = trim($name), ' ') ? [Str::beforeLast($name, ' '), Str::afterLast($name, ' ')] : ['', $name];
        $company->contacts()->create(['first_name' => mb_substr($first, 0, 120) ?: null, 'last_name' => mb_substr($last ?: strstr($email, '@', true) ?: $email, 0, 120), 'email_normalized' => $email, 'email_since' => now(), 'invoice_recipient' => false]);
        app(AuditLog::class)->record('crm.company.updated', $company, ['fields' => [], 'parts' => ['contacts']], $actor);
    }

    public function search(string $text): array
    {
        $query = Company::query();
        Contains::where($query, 'name', $text);

        return array_values($query->get(['id'])->map(fn (Company $c): string => $c->id)->all());
    }

    public function vatIdHint(string $id, string $vatId, string $country, string $day): ?string
    {
        $company = Company::query()->find($id);

        return $company === null ? null : app(VatRegister::class)->hint($company, $vatId, $country, $day);
    }

    public function isVatId(string $vatId, string $country): bool
    {
        return VatId::isValid(VatId::normalize($vatId), $country);
    }
}

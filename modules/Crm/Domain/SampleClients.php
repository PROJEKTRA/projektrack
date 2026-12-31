<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use App\Samples\Samples;
use App\Samples\SampleSource;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\SampleCustomer;

/** Three invented clients with a contact each (S-1798). */
final class SampleClients implements SampleCustomer, SampleSource
{
    /** Invented; no such firm is meant. */
    private const array NAMES = ['Lipa', 'Orbita', 'Vidra'];

    public function __construct(private readonly Companies $companies, private readonly TenantContext $tenant, private readonly FileStore $files) {}

    public function module(): string
    {
        return 'crm';
    }

    public function place(): int
    {
        return 10;
    }

    public function right(): string
    {
        return 'crm.manage';
    }

    public function tables(): array
    {
        return ['companies', 'contacts'];
    }

    public function parts(): array
    {
        return ['addresses', 'company_tax_profiles'];
    }

    public function make(array $ids, User $actor, string $locale): array
    {
        $made = ['companies' => [], 'contacts' => []];
        foreach (self::NAMES as $i => $name) {
            $company = $this->create($name, $i + 1, 'info@'.strtolower($name).'.example', $locale, $actor);
            $made['companies'][$company->id] = $company->name;
            foreach ($company->contacts()->get() as $contact) {
                $made['contacts'][$contact->id] = self::contact($contact);
            }
        }

        return $made;
    }

    private function create(string $name, int $street, ?string $email, string $locale, User $actor): Company
    {
        $home = $this->tenant->current();

        return $this->companies->create([
            'company' => ['name' => Samples::mark($name, $locale), 'kind' => 'customer', 'document_locale' => $locale, 'currency' => $home->base_currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
            'tax' => ['tax_status' => 'domestic', 'country_code' => $home->country_code],
            'address' => ['line1' => __('crm:samples.street', ['number' => $street], $locale), 'postal_code' => '00000', 'city' => __('crm:samples.city', [], $locale), 'country_code' => $home->country_code],
            'contacts' => [['first_name' => null, 'last_name' => __('crm:samples.contact', [], $locale), 'email' => $email, 'invoice_recipient' => true]],
        ], $actor);
    }

    public function one(string $locale, User $actor): array
    {
        $company = $this->create('Breza', count(self::NAMES) + 1, null, $locale, $actor);
        $made = ['companies' => [$company->id => $company->name], 'contacts' => []];
        foreach ($company->contacts()->get() as $contact) {
            $made['contacts'][$contact->id] = self::contact($contact);
        }

        return $made;
    }

    public function names(array $ids): array
    {
        $names = [];
        foreach (Company::query()->whereIn('id', $ids['companies'] ?? [])->orderBy('number')->get(['id', 'name']) as $company) {
            $names[$company->id] = $company->name;
        }
        // A real person entered over the invented one is no sample any more.
        foreach (Contact::query()->whereIn('id', $ids['contacts'] ?? [])->orderBy('id')->get() as $contact) {
            $names[$contact->id] = self::contact($contact);
        }

        return $names;
    }

    private static function contact(Contact $contact): string
    {
        return mb_substr(implode(' ', array_filter([$contact->first_name, $contact->last_name, $contact->email_normalized, $contact->phone])), 0, 191);
    }

    public function remove(array $ids, User $actor): void
    {
        $companies = $ids['companies'] ?? [];
        $files = Company::query()->whereIn('id', $companies)->whereNotNull('logo_file_id')->pluck('logo_file_id')->all();
        Contact::query()->whereIn('id', $ids['contacts'] ?? [])->delete();
        Address::query()->where('owner_type', 'company')->whereIn('owner_id', $companies)->delete();
        CompanyTaxProfile::query()->whereIn('company_id', $companies)->delete();
        Company::query()->whereIn('id', $companies)->delete();
        DB::afterCommit(function () use ($files, $actor): void {
            foreach (StoredFile::query()->whereKey($files)->get() as $file) {
                $this->files->delete($file, $actor);
            }
        });
    }
}

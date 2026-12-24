<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Audit\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyCsv;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\VatId;

/**
 * Clients from a CSV file (S-1753). Each row is checked as the form checks it and created as the form
 * creates it. A row that is known already is left out, so a client that exists is never changed.
 *
 * @phpstan-import-type CompanyData from Companies
 *
 * @phpstan-type Item array{row: int, status: string, name: string, city: string, country_code: string, tax_status: string, messages: list<string>}
 * @phpstan-type Result array{rows: int, created: int, new: int, double: int, failed: int, columns: list<string>, mapping: array<string, int>, items: list<Item>}
 */
final class CompanyImport
{
    /** What a column may fill, and where the form has it. */
    public const array FIELDS = [
        'name' => 'name', 'legal_name' => 'legal_name',
        'line1' => 'address.line1', 'line2' => 'address.line2', 'postal_code' => 'address.postal_code', 'city' => 'address.city', 'region' => 'address.region', 'country_code' => 'address.country_code',
        'vat_id' => 'tax.vat_id', 'tax_number' => 'tax.tax_number', 'tax_status' => 'tax.tax_status',
        'kind' => 'kind', 'document_locale' => 'document_locale', 'currency' => 'currency', 'payment_days' => 'payment_days', 'einvoice_format' => 'einvoice_format', 'leitweg_id' => 'leitweg_id',
        ...self::CONTACT,
    ];

    private const array CONTACT = ['first_name' => 'contacts.0.first_name', 'last_name' => 'contacts.0.last_name', 'email' => 'contacts.0.email', 'phone' => 'contacts.0.phone'];

    /** Rows shown of each kind; all of them are counted. */
    private const int SHOWN = 100;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Settings $settings,
        private readonly CompanyInput $input,
        private readonly Companies $companies,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array<string, int>|null  $mapping  field => column; null takes the columns whose heading is known
     * @return Result
     */
    public function check(string $content, ?array $mapping, User $user): array
    {
        return $this->sort($content, $mapping, $user)['result'];
    }

    /**
     * Creates the valid new clients of the file and leaves out the others.
     *
     * @param  array<string, int>|null  $mapping
     * @return Result
     */
    public function run(string $content, ?array $mapping, User $user): array
    {
        return DB::transaction(function () use ($content, $mapping, $user): array {
            // Before the rows are compared: nobody else adds a client meanwhile.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            ['result' => $result, 'new' => $new] = $this->sort($content, $mapping, $user);
            foreach ($new as $data) {
                $this->companies->create($data, $user);
            }
            $this->audit->record('crm.company.imported', null, ['count' => count($new)], $user);

            return [...$result, 'created' => count($new)];
        }, 3);
    }

    /**
     * @param  array<string, int>|null  $mapping
     * @return array{result: Result, new: list<CompanyData>}
     */
    private function sort(string $content, ?array $mapping, User $user): array
    {
        ['columns' => $columns, 'rows' => $rows] = CompanyCsv::read($content);
        $mapping ??= $this->guess($columns, $user);
        $known = $this->known();
        $items = ['error' => [], 'double' => [], 'new' => []];
        $count = ['error' => 0, 'double' => 0, 'new' => 0];
        $new = [];
        foreach ($rows as $number => $cells) {
            $input = $this->form($cells ?? [], $mapping);
            $name = self::text($input, 'name');
            // The keys by which a client is known: the name and the VAT ID.
            $keys = array_filter(['name' => self::same($name), 'vat_id' => VatId::normalize(self::text($input, 'tax.vat_id'))]);
            $status = 'new';
            $messages = [];
            if ($cells === null) {
                [$status, $messages] = ['error', [(string) __('crm:import.error.cells')]];
            }
            foreach ($cells === null ? [] : $keys as $key => $value) {
                $holder = $known[$key][$value] ?? null;
                if ($holder !== null) {
                    $status = 'double';
                    $messages = [(string) (is_int($holder) ? __('crm:import.double.row', ['row' => $holder]) : __("crm:import.double.{$key}", ['number' => $holder]))];
                    break;
                }
            }
            if ($status === 'new') {
                try {
                    $new[] = $this->input->validate($input, $user, true);
                    foreach ($keys as $key => $value) {
                        $known[$key][$value] = $number;
                    }
                } catch (ValidationException $e) {
                    [$status, $messages] = ['error', array_values(array_unique(Lists::strings(Arr::flatten($e->errors()))))];
                }
            }
            if (++$count[$status] <= self::SHOWN) {
                $items[$status][] = [
                    'row' => $number, 'status' => $status, 'name' => mb_substr($name, 0, 191), 'city' => mb_substr(self::text($input, 'address.city'), 0, 120),
                    'country_code' => mb_substr(self::text($input, 'address.country_code'), 0, 2), 'tax_status' => mb_substr(self::text($input, 'tax.tax_status'), 0, 32), 'messages' => $messages,
                ];
            }
        }

        return ['new' => $new, 'result' => [
            'rows' => count($rows), 'created' => 0, 'new' => $count['new'], 'double' => $count['double'], 'failed' => $count['error'],
            'columns' => array_map(fn (string $column): string => mb_substr($column, 0, 60), $columns), 'mapping' => $mapping, 'items' => [...$items['error'], ...$items['double'], ...$items['new']],
        ]];
    }

    /**
     * A row as the form would send it: what the file leaves open is what the form starts with.
     *
     * @param  list<string>  $cells
     * @param  array<string, int>  $mapping
     * @return array<array-key, mixed>
     */
    private function form(array $cells, array $mapping): array
    {
        $home = $this->tenant->current();
        $row = [];
        foreach ($mapping as $field => $column) {
            $row[$field] = ($cells[$column] ?? '') === '' ? null : $cells[$column];
        }
        $row['country_code'] = strtoupper($row['country_code'] ?? $home->country_code ?? '');
        $row += ['name' => null, 'line1' => null, 'city' => null];
        // Only a VAT ID tells that a client abroad is a business. Nothing else about the tax is guessed.
        $row['tax_status'] ??= match (true) {
            $row['country_code'] === $home->country_code || ($row['vat_id'] ?? null) === null => 'domestic',
            in_array($row['country_code'], VatId::euCountries(), true) => 'eu_business',
            default => 'non_eu_business',
        };
        $row['kind'] ??= 'customer';
        $row['document_locale'] ??= $home->default_locale;
        $row['currency'] ??= $home->base_currency;
        $row['payment_days'] ??= $this->settings->get('crm.payment_days');
        $row['einvoice_format'] ??= 'pdf';
        $contact = array_filter(array_intersect_key($row, self::CONTACT), fn (mixed $value): bool => $value !== null);
        if ($contact !== []) {
            // An address without a person is kept under the name of the client, as for a prospect.
            $row['last_name'] ??= mb_substr((string) $row['name'], 0, 120);
        }
        $input = [];
        foreach ($contact === [] ? array_diff_key($row, self::CONTACT) : $row as $field => $value) {
            Arr::set($input, self::FIELDS[$field], $value);
        }
        Arr::set($input, 'tax.country_code', $row['country_code']);
        if ($contact !== []) {
            Arr::set($input, 'contacts.0.invoice_recipient', true);
        }

        return $input;
    }

    /**
     * The columns whose heading is the name of a field, as the API writes it or as the form shows it.
     *
     * @param  list<string>  $columns
     * @return array<string, int>
     */
    private function guess(array $columns, User $user): array
    {
        $columns = array_map(mb_strtolower(...), $columns);
        $mapping = [];
        foreach (array_keys($user->can('crm.contacts.manage') ? self::FIELDS : array_diff_key(self::FIELDS, self::CONTACT)) as $field) {
            $label = mb_strtolower((string) __('crm:field.'.($field === 'country_code' ? 'country' : $field)));
            $column = array_find_key($columns, fn (string $heading): bool => $heading === $field || $heading === $label);
            if ($column !== null) {
                $mapping[$field] = $column;
            }
        }

        return $mapping;
    }

    /** @return array{name: array<string, string|int>, vat_id: array<string, string|int>} number of the client, by name and by VAT ID */
    private function known(): array
    {
        $known = ['name' => [], 'vat_id' => []];
        $numbers = [];
        foreach (Company::query()->orderByDesc('number')->get(['id', 'number', 'name', 'legal_name']) as $company) {
            $numbers[$company->id] = $company->number;
            foreach (array_filter([$company->legal_name, $company->name]) as $name) {
                $known['name'][self::same($name)] = $company->number;
            }
        }
        foreach (CompanyTaxProfile::query()->whereNotNull('vat_id')->get(['company_id', 'vat_id']) as $tax) {
            $known['vat_id'][VatId::normalize((string) $tax->vat_id)] = $numbers[$tax->company_id];
        }

        return $known;
    }

    /** A name without the differences nobody means: case and spaces. */
    private static function same(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /** @param array<array-key, mixed> $input */
    private static function text(array $input, string $path): string
    {
        $value = Arr::get($input, $path);

        return is_string($value) ? $value : '';
    }
}

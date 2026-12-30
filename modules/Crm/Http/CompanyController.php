<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\I18n\Countries;
use App\I18n\Locales;
use App\I18n\TenantLanguages;
use App\I18n\UsStates;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\ClientLooks;
use Modules\Crm\Contracts\ClientPanel;
use Modules\Crm\Contracts\ClientRates;
use Modules\Crm\Contracts\ClientRoundings;
use Modules\Crm\Contracts\ClientTax;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\Prospects;
use Modules\Crm\Domain\TaxStatus;
use Modules\Crm\Domain\VatId;
use Modules\Crm\Domain\VatRegister;

/**
 * Customers (S-0939): list, details and the one dialog that saves everything.
 */
class CompanyController extends Controller
{
    private const array TAX_CASE = ['type' => 'object', 'required' => ['tax', 'suggestion'], 'properties' => [
        'tax' => ['type' => ['object', 'null'], 'required' => ['case', 'reason', 'text'], 'properties' => ['case' => ['type' => ['string', 'null']], 'reason' => ['type' => ['string', 'null']], 'text' => ['type' => 'string']]],
        'suggestion' => ['type' => ['object', 'null'], 'required' => ['status', 'ask'], 'properties' => ['status' => ['type' => ['string', 'null'], 'enum' => ['domestic', 'eu_business', 'non_eu_business', null]], 'ask' => ['type' => ['string', 'null'], 'enum' => ['vat_id', 'kind', null]]]],
    ]];

    private const array TAX_INPUT = ['type' => 'object', 'required' => ['tax'], 'properties' => [
        'tax' => ['type' => 'object', 'required' => ['tax_status', 'country_code'], 'properties' => ['tax_status' => ['type' => 'string', 'enum' => CompanyTaxProfile::STATUSES], 'country_code' => ['type' => 'string'], 'vat_id' => ['type' => ['string', 'null'], 'maxLength' => 40]]],
        'address' => ['type' => ['object', 'null'], 'required' => ['country_code'], 'properties' => ['postal_code' => ['type' => ['string', 'null']], 'region' => ['type' => ['string', 'null']], 'country_code' => ['type' => 'string']]],
        'company_id' => ['type' => ['string', 'null']],
    ]];

    public function index(Request $request, Locales $locales, TenantContext $tenant): Response
    {
        $search = trim($request->string('search')->limit(100, '')->toString());
        $status = $request->query('status') === 'archived' ? 'archived' : 'active';
        $user = $this->currentUser($request);
        // Whoever keeps the tax data sees which clients no longer go with the country of the company (S-1791).
        $misfits = $user->can('crm.tax_profile.manage') ? TaxStatus::misfits(Company::query()->where('status', 'active'), $tenant->current()->country_code)->count() : 0;
        $check = $misfits > 0 && $request->query('tax') === 'check';
        // Whose person in charge has left (S-2002).
        $left = $user->can('crm.manage') ? Company::left(Company::query()->where('status', 'active'))->count() : 0;
        $orphans = $left > 0 && $request->query('owner') === 'left';
        $query = CompanySearch::query($search, $status);
        $orphans && Company::left($query);
        $companies = ($check ? TaxStatus::misfits($query, $tenant->current()->country_code) : $query)->paginate(50)->withQueryString();
        $cities = Address::query()->where('owner_type', 'company')->whereIn('owner_id', $companies->pluck('id'))->get()->keyBy('owner_id');

        return Inertia::render('Crm::Companies', [
            'companies' => $companies->through(fn (Company $company): array => [
                ...$company->only(['id', 'number', 'name', 'kind']),
                'city' => $cities->get($company->id)?->city,
                'country' => $cities->get($company->id)?->country_code,
            ]),
            'search' => $search,
            'status' => $status,
            'misfits' => $misfits,
            'check' => $check,
            'left' => $left,
            'orphans' => $orphans,
            'form' => $this->form($user, $locales, $tenant),
        ]);
    }

    public function show(Request $request, string $company, Companies $companies, Locales $locales, TenantContext $tenant, Prospects $prospects, VatRegister $register): Response
    {
        $model = Company::query()->findOrFail($company);

        return Inertia::render('Crm::Company', [
            'company' => $companies->describe($model),
            // The hourly rates in force for this client, for who manages them (S-1721).
            'rates' => app(ClientRates::class)->of($model->id, $this->currentUser($request)),
            'rounding' => app(ClientRoundings::class)->of($model->id, $this->currentUser($request)),
            'look' => app(ClientLooks::class)->of($model->id, $this->currentUser($request)),
            'panel' => app(ClientPanel::class)->of($model->id, $this->currentUser($request)),
            'logoUrl' => CompanyLogoController::url($model),
            // The day the data of an unused prospect goes.
            'prospectEndsOn' => $prospects->erasedOn($model)?->toDateString(),
            // Only where sales tax exists.
            'certificates' => $tenant->current()->country_code === 'US' ? CertificateController::of($company) : null,
            'states' => $tenant->current()->country_code === 'US' ? UsStates::NAMES : [],
            'vatCheck' => VatCheckController::of($model, $register),
            'form' => $this->form($this->currentUser($request), $locales, $tenant),
        ]);
    }

    public function store(Request $request, CompanyInput $input, Companies $companies): RedirectResponse
    {
        $user = $this->currentUser($request);
        $company = $companies->create($input->validate($request->all(), $user, true), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:saved')]);

        return to_route('crm.companies.show', $company->id);
    }

    public function update(Request $request, string $company, CompanyInput $input, Companies $companies): RedirectResponse
    {
        $user = $this->currentUser($request);
        $model = Company::query()->findOrFail($company);
        $companies->update($model, $input->validate($request->all(), $user, false, $model->currency, $model->document_locale, $model->account_owner_id), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:saved')]);

        return to_route('crm.companies.show', $company);
    }

    /** The tax case of the client in the open form, and the status that would go with its country (S-1791). Nothing is saved. */
    public function taxCase(Request $request, ClientTax $cases, TenantContext $tenant): JsonResponse
    {
        $request->validate([
            'tax' => ['required', 'array:tax_status,country_code,vat_id,tax_number,valid_from'],
            'tax.tax_status' => ['required', Rule::in(CompanyTaxProfile::STATUSES)],
            'tax.country_code' => ['required', Rule::in(Countries::CODES)],
            'tax.vat_id' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'array:line1,line2,postal_code,city,region,country_code'],
            'address.postal_code' => ['nullable', 'string', 'max:20'],
            'address.region' => ['nullable', 'string', 'max:120'],
            'address.country_code' => ['required_with:address', Rule::in(Countries::CODES)],
            'company_id' => ['nullable', 'string', 'ulid'],
        ]);
        $vatId = VatId::normalize($request->string('tax.vat_id')->toString()) ?: null;
        $tax = ['tax_status' => $request->string('tax.tax_status')->toString(), 'country_code' => $request->string('tax.country_code')->toString(), 'vat_id' => $vatId];
        $address = $request->filled('address') ? [
            'postal_code' => $request->string('address.postal_code')->toString(), 'region' => $request->string('address.region')->toString(), 'country_code' => $request->string('address.country_code')->toString(),
        ] : null;
        // Half a number is none: saving refuses it as well.
        $case = $cases->of(['vat_id' => VatId::isValid((string) $vatId, $tax['country_code']) ? $vatId : null] + $tax, $address, strtolower($request->string('company_id')->toString()));

        return response()->json(['tax' => $case, 'suggestion' => $case === null ? null : TaxStatus::suggest($tax['tax_status'], $tax['country_code'], $vatId, $tenant->current()->country_code)]);
    }

    #[ApiOperation(summary: 'Which tax case an invoice for a customer with these tax data would have today, and the tax status that would fit the country. Nothing is saved, and the invoice decides again on its own day. "tax" is null while invoices and quotes are both switched off; "ask" says what is missing for a suggestion: the VAT ID, or whether it is a business.', scope: 'crm:read', permission: 'crm.tax_profile.manage', response: self::TAX_CASE, request: self::TAX_INPUT, tag: 'crm')]
    public function apiTaxCase(Request $request, ClientTax $cases, TenantContext $tenant): JsonResponse
    {
        return $this->taxCase($request, $cases, $tenant);
    }

    /** @return array<string, mixed> choices and rights the dialog needs */
    private function form(User $user, Locales $locales, TenantContext $tenant): array
    {
        $home = $tenant->current();

        return [
            'kinds' => Company::KINDS,
            'taxStatuses' => CompanyTaxProfile::STATUSES,
            'einvoiceFormats' => Company::EINVOICE_FORMATS,
            'channels' => Company::CHANNELS,
            'people' => $user->can('crm.manage') ? CompanyInput::owners()->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all() : [],
            'locales' => array_map(fn (string $locale): array => ['code' => $locale, 'name' => locale_get_display_name($locale, $locale) ?: $locale], $locales->reviewed()),
            'defaults' => ['country' => $home->country_code, 'currency' => $home->base_currency, 'locale' => app(TenantLanguages::class)->official(), 'payment_days' => app(Settings::class)->get('crm.payment_days')],
            'can' => [
                'manage' => $user->can('crm.manage'),
                'create' => $user->can('crm.manage') && $user->can('crm.tax_profile.manage'),
                'contacts' => $user->can('crm.contacts.manage'),
                'tax' => $user->can('crm.tax_profile.manage'),
            ],
        ];
    }
}

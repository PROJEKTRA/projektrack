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
use App\I18n\Countries;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Modules\Crm\Contracts\ClientTax;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\TaxStatus;
use Modules\Crm\Domain\VatId;

/** "New customer Demo d.o.o. from Zenica, VAT number ..." (S-1862). */
final class CreateCompany implements Action
{
    public function __construct(private readonly CompanyInput $input, private readonly Companies $companies, private readonly TenantContext $tenant, private readonly TenantLanguages $languages, private readonly Settings $settings, private readonly ChangeCompany $change, private readonly ClientTax $tax) {}

    public function key(): string
    {
        return 'create_company';
    }

    public function module(): string
    {
        return 'crm';
    }

    public function shape(): string
    {
        return '{"action":"create_company","name":name of the new customer,"kind":"customer","partner" or "supplier","country":two letters such as "BA","street":street and number,"postal_code":,"city":,"vat_id":VAT number,"tax_number":other number of the tax office,"currency":three letters such as "BAM" in which it is invoiced,"contact":name of a person there,"email":,"phone":}';
    }

    public function takes(): array
    {
        return ['name' => 'name', 'kind' => 'word', 'country' => 'country', 'street' => 'name', 'postal_code' => 'name', 'city' => 'name', 'vat_id' => 'name', 'tax_number' => 'name', 'currency' => 'currency', 'contact' => 'name', 'email' => 'name', 'phone' => 'name'];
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
        $home = $this->tenant->current();
        $own = VatId::normalize($this->tax->ownVatId());
        $ownName = $this->tax->ownName();
        if (($own !== '' && VatId::normalize($given->text('vat_id') ?? '') === $own) || ($ownName !== '' && ChangeCompany::same($given->text('name') ?? '', $ownName))) {
            throw Refused::noMatch('crm:assistant.own');
        }
        $there = $this->change->find($given);
        if (count($there) === 1) {
            return $this->change->step($there[0], $given, $user);
        }
        // The form of the page starts with the own country as well.
        $country = $given->text('country') ?? ($given->document() ? '' : $home->country_code);
        $country = in_array($country, Countries::CODES, true) ? $country : null;
        $vat = $given->text('vat_id');
        // Only what follows from the country and the number. Whether somebody is a business, a private person or exempt is for a person to say.
        $status = $country === null ? null : (TaxStatus::fits('domestic', $country, $home->country_code) ? 'domestic' : TaxStatus::suggest('domestic', $country, $vat, $home->country_code)['status']);
        $fields = [
            Field::of('name', 'crm:field.name', $given->text('name'), true)->from($given, 'name'),
            Field::choice('kind', 'crm:field.kind', Field::words('crm:kind.', Company::KINDS), value: $given->one('kind', Company::KINDS) ?? 'customer')->from($given, 'kind'),
            Field::of('address.line1', 'crm:field.line1', $given->text('street'), true)->from($given, 'street'),
            Field::of('address.postal_code', 'crm:field.postal_code', $given->text('postal_code'))->from($given, 'postal_code'),
            Field::of('address.city', 'crm:field.city', $given->text('city'), true)->from($given, 'city'),
            Field::of('address.country_code', 'crm:field.country', $country, true, 'country')->from($given, 'country'),
            Field::of('tax.vat_id', 'crm:field.vat_id', $vat)->from($given, 'vat_id'),
            Field::of('tax.tax_number', 'crm:field.tax_number', $given->text('tax_number'))->from($given, 'tax_number'),
            Field::choice('tax.tax_status', 'crm:field.tax_status', Field::words('crm:tax.', CompanyTaxProfile::STATUSES), value: $status),
            Field::of('currency', 'crm:field.currency', $given->text('currency') ?? ($given->doubt('currency') === null ? $home->base_currency : null), true)->from($given, 'currency'),
        ];
        $note = $there === [] ? null : (string) __('crm:assistant.several');
        if ($given->any('contact', 'email', 'phone')) {
            if ($user->can('crm.contacts.manage')) {
                // The last word is the family name, as people write it.
                $words = preg_split('/\s+/u', $given->text('contact') ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $last = array_pop($words);
                array_push($fields, Field::of('contacts.0.first_name', 'crm:field.first_name', $words === [] ? null : implode(' ', $words))->from($given, 'contact'), Field::of('contacts.0.last_name', 'crm:field.last_name', $last, true)->from($given, 'contact'),
                    Field::of('contacts.0.email', 'crm:field.email', $given->text('email'))->from($given, 'email'), Field::of('contacts.0.phone', 'crm:field.phone', $given->text('phone'))->from($given, 'phone'), Field::yes('contacts.0.invoice_recipient', 'crm:field.invoice_recipient', false));
            } else {
                $note = trim("{$note} ".__('crm:assistant.no_contact'));
            }
        }

        return new Step($fields, $given->text('name'), 'company', $note);
    }

    public function run(User $user, array $values): Done
    {
        $data = Arr::undot($values);
        $home = $this->tenant->current();
        $country = Arr::get($data, 'address.country_code');
        Arr::set($data, 'tax.country_code', $country);
        // What the form of the page starts with.
        $data += ['document_locale' => $this->languages->official(), 'currency' => $home->base_currency, 'payment_days' => $this->settings->get('crm.payment_days'), 'einvoice_format' => 'pdf'];
        $company = $this->companies->create($this->input->validate($data, $user, true), $user);

        return new Done($company->id, "{$company->number} {$company->name}", route('crm.companies.show', $company->id, false));
    }
}

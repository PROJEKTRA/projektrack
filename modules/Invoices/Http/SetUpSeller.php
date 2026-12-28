<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Iban;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * The own company from a letterhead or an old invoice (S-1865). It only fills in
 * the settings page: saved is there, with its checks and its confirmation. The
 * VAT status is never read from a document.
 */
final class SetUpSeller implements Action
{
    /** What a document says, and the setting it belongs to. */
    private const array FIELDS = [
        'name' => 'invoices.legal_name', 'street' => 'invoices.street', 'postal_code' => 'invoices.postal_code', 'city' => 'invoices.city', 'region' => 'invoices.region',
        'tax_number' => 'invoices.tax_number', 'vat_id' => 'invoices.vat_id', 'register_number' => 'invoices.register_number', 'register_court' => 'invoices.register_court', 'directors' => 'invoices.directors',
        'bank' => 'invoices.bank', 'iban' => 'invoices.iban', 'bic' => 'invoices.bic', 'phone' => 'invoices.contact_phone', 'email' => 'invoices.contact_email', 'payment_days' => 'crm.payment_days',
    ];

    /** Of another company they would send its money, or its tax, to the wrong place. */
    private const array OF_ONE_COMPANY = ['tax_number', 'vat_id', 'register_number', 'register_court', 'directors', 'bank', 'iban', 'bic'];

    /** Says that it charges no VAT, in the languages of the program. */
    private const string NO_VAT = '/§\s*19\b.{0,20}UStG|Kleinunternehmer|small (?:business|enterprise)|not registered for VAT|ni(?:je|smo|su) (?:u (?:sistemu PDV|PDV(?:-\w+)? sistemu)|(?:registrovan\S* )?(?:PDV obvezni[kc]|obvezni[kc]\S* PDV))|franchise (?:en base )?de TVA|293 ?B|r[ée]gimen de franquicia|غير (?:مسجلة?|خاضعة?) (?:في|ل)\s?(?:ال|ل)?ضريبة|معاف از مالیات/iu';

    public function __construct(private readonly Settings $settings, private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'set_up_seller';
    }

    public function module(): string
    {
        return 'invoices';
    }

    public function shape(): string
    {
        return '{"action":"set_up_seller","name":legal name of the company itself,"street":street and number,"postal_code":text,"city":text,"region":text,"tax_number":text,"vat_id":VAT number,"register_number":number in the register of companies,"register_court":where it is registered,"directors":names of the directors,"bank":name of its bank,"iban":text,"bic":text,"phone":text,"email":text,"payment_days":number of days in which its invoices are to be paid}';
    }

    public function takes(): array
    {
        return [...array_fill_keys(array_keys(self::FIELDS), 'name'), 'payment_days' => 'number'];
    }

    public function scopes(): array
    {
        return ['core:admin'];
    }

    public function may(User $user): bool
    {
        return $user->can('core.settings.manage');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $fields = [];
        $stored = fn (string $setting): string => is_scalar($kept = $this->settings->get($setting)) ? (string) $kept : '';
        $note = [__('invoices:assistant.seller_note')];
        $name = $given->text('name');
        $other = $name !== null && $stored('invoices.legal_name') !== '' && Field::change('name', '', $name, $stored('invoices.legal_name')) !== null;
        if ($other) {
            $note[] = __('invoices:assistant.seller_other', ['name' => $name]);
        }
        // A paper that does not say whose it is, such as one with the name in a picture.
        $ownVat = $stored('invoices.vat_id');
        $unnamed = $name === null && $stored('invoices.legal_name') !== '' && ($ownVat === '' || Field::change('vat_id', '', $given->text('vat_id') ?? '', $ownVat) !== null);
        if ($unnamed && $given->any(...self::OF_ONE_COMPANY)) {
            $note[] = __('invoices:assistant.seller_unnamed');
        }
        if ($given->says(self::NO_VAT)) {
            $note[] = __('invoices:assistant.seller_status');
        }
        foreach (self::FIELDS as $key => $setting) {
            $said = $given->text($key);
            if ($said === null || (($other || $unnamed) && in_array($key, self::OF_ONE_COMPANY, true))) {
                continue;
            }
            if ($key === 'iban' && ! Iban::valid($said)) {
                $note[] = __('invoices:assistant.seller_iban');

                continue;
            }
            if ($key === 'vat_id' && ! $this->companies->isVatId($said, $this->tenant->current()->country_code)) {
                $note[] = __('invoices:assistant.seller_vat');

                continue;
            }
            $field = Field::change($setting, str_replace('.', ':settings.', $setting), $said, $stored($setting));
            if ($field !== null) {
                $fields[] = $field->from($given, $key);
                if ($key === 'iban' && $given->text('bic') === null) {
                    $note[] = __('invoices:assistant.seller_bic');
                }
            }
        }
        $note[] = $given->unsure(array_map(fn (string $setting): string => str_replace('.', ':settings.', $setting), self::FIELDS));
        $note = array_filter($note, is_string(...));
        if ($fields === []) {
            // Something left out is not the same as nothing that differs.
            throw count($note) > 1 ? new Refused('no_match', implode(' ', array_slice($note, 1))) : Refused::noMatch('invoices:assistant.seller_same');
        }

        return new Step($fields, note: implode(' ', $note), page: route('admin.settings.index', [], false));
    }

    /** Never here: the page asks who it is and checks what is saved. */
    public function run(User $user, array $values): Done
    {
        abort(403);
    }
}

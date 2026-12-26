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

    public function __construct(private readonly Settings $settings) {}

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
        return [...array_fill_keys(array_keys(self::FIELDS), 'text'), 'payment_days' => 'number'];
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
        $note = __('invoices:assistant.seller_note');
        foreach (self::FIELDS as $key => $setting) {
            $said = $given->text($key);
            if ($said === null) {
                continue;
            }
            if ($key === 'iban' && ! Iban::valid($said)) {
                $note .= ' '.__('invoices:assistant.seller_iban');

                continue;
            }
            $kept = $this->settings->get($setting);
            $field = Field::change($setting, str_replace('.', ':settings.', $setting), $said, is_scalar($kept) ? (string) $kept : '');
            if ($field !== null) {
                $fields[] = $field->from($given, $key);
            }
        }
        if ($fields === []) {
            throw Refused::noMatch('invoices:assistant.seller_same');
        }

        return new Step($fields, note: $note, page: route('admin.settings.index', [], false));
    }

    /** Never here: the page asks who it is and checks what is saved. */
    public function run(User $user, array $values): Done
    {
        abort(403);
    }
}

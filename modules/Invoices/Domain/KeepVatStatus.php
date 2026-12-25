<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * Another VAT status needs its first day once documents exist: services before it keep the old one
 * (S-1787). While there is nothing yet, the answer counts from the beginning.
 */
final class KeepVatStatus
{
    public function __construct(private readonly Settings $settings, private readonly CompanyBasics $basics, private readonly VatStatus $status, private readonly TenantContext $tenant) {}

    public function handle(SettingsSaving $saving): void
    {
        $status = $saving->values['vat_status'] ?? null;
        $before = $saving->component === 'invoices' ? $this->settings->get('invoices.vat_status') : null;
        if (! is_string($status) || ! is_string($before) || $status === $before) {
            return;
        }
        if (! VatStatus::fits($this->tenant->current()->country_code, $status)) {
            throw ValidationException::withMessages(['vat_status' => __('invoices:errors.vat_status_country')]);
        }
        if ($saving->from !== null) {
            $this->status->change($before, $status, $saving->from, $saving->actor);
        } elseif ($this->basics->locked()['country'] !== null || $this->status->latest() !== null) {
            throw ValidationException::withMessages(['vat_status_from' => __('invoices:errors.vat_status_from'), 'vat_status' => __('invoices:errors.vat_status_from')]);
        }
    }
}

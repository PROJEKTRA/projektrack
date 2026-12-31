<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Settings\Settings;
use App\Settings\SettingsSaving;

/**
 * The layout can also be changed on the general settings page: the look before goes into the history there
 * too (S-1704). The design page keeps its own versions, so only that route is listened to.
 */
final class KeepLayoutVersion
{
    public function __construct(private readonly Settings $settings) {}

    public function handle(SettingsSaving $saving): void
    {
        if ($saving->component !== 'invoices' || ! request()->routeIs('admin.settings.update', 'api.v1.settings.update')) {
            return;
        }
        $before = $this->settings->get('invoices.design');
        $before = is_string($before) ? $before : 'classic';
        $after = $saving->values['design'] ?? null;
        if ($before !== (is_string($after) ? $after : 'classic')) {
            InvoiceDesignVersion::query()->create(['document' => 'invoices', 'options' => InvoiceDesign::current()->look($before), 'created_by' => request()->user()?->getAuthIdentifier()]);
        }
    }
}

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Documents\Numbers;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * The numbering settings fit each other and the numbers already issued (S-1711).
 */
final class CheckNumbering
{
    public function __construct(private readonly Settings $settings, private readonly Numbers $numbers, private readonly TenantContext $tenant) {}

    public function handle(SettingsSaving $saving): void
    {
        if ($saving->component !== 'invoices') {
            return;
        }
        $values = $saving->values;
        $year = is_int($values['number_start_year'] ?? null) ? $values['number_start_year'] : null;

        foreach (['invoice' => 'number_start', 'cancellation' => 'cancellation_start'] as $type => $name) {
            $start = $values[$name] ?? null;
            $refusal = $this->numbers->startRefusal($type, $start, $year, $start !== $this->settings->get("invoices.{$name}"), $year !== $this->settings->get('invoices.number_start_year'), $this->tenant->current()->timezone);
            if ($refusal === 'taken') {
                throw ValidationException::withMessages([$name => __('invoices:problem.number_start_taken', ['year' => $year])]);
            }
            if ($refusal === 'issued') {
                throw ValidationException::withMessages([$name => __('invoices:problem.number_start_issued')]);
            }
            if ($refusal === 'year') {
                throw ValidationException::withMessages(['number_start_year' => __('invoices:problem.number_start_year')]);
            }
        }

        // The two series never print the same number: without a prefix in one format, the other carries one with a letter.
        $has = fn (string $key): bool => str_contains(is_string($values[$key] ?? null) ? $values[$key] : Numbers::PATTERN, '{prefix}');
        $letters = fn (string $key, string $usual): bool => preg_match('/[A-Z]/', is_string($values[$key] ?? null) ? $values[$key] : $usual) === 1;
        $lacking = ! $has('number_pattern') || ! $has('cancellation_pattern');
        $marked = ($has('number_pattern') && $letters('number_prefix', 'INV')) || ($has('cancellation_pattern') && $letters('cancellation_prefix', 'CN'));
        if ($lacking && ! $marked) {
            throw ValidationException::withMessages(['number_pattern' => __('invoices:problem.number_pattern')]);
        }
    }
}

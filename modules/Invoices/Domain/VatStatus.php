<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * The VAT status of the company on a day. The tax of a service follows the day of the service, not the
 * day of the invoice, so a change counts from its first day only.
 */
final class VatStatus
{
    /** @var array<string, list<array{from: string, before: string}>> by tenant, the oldest first */
    private array $changes = [];

    public function __construct(private readonly Settings $settings, private readonly TenantContext $tenant) {}

    /** @param  string|null  $date  Y-m-d; today of the company without one */
    public function on(?string $date = null): string
    {
        $date ??= now($this->tenant->current()->timezone)->toDateString();
        foreach ($this->changes() as $change) {
            if ($date < $change['from']) {
                return $change['before'];
            }
        }
        $status = $this->settings->get('invoices.vat_status');

        return is_string($status) ? $status : '';
    }

    /** Whether the status changes inside the period, so that no single tax fits all of it. */
    public function changesWithin(string $from, string $to): bool
    {
        return array_any($this->changes(), fn (array $change): bool => $from < $change['from'] && $change['from'] <= $to);
    }

    /** @return array{from: string, before: string}|null the newest change */
    public function latest(): ?array
    {
        return array_last($this->changes());
    }

    /** What a company of the country can be. */
    public static function fits(string $country, string $status): bool
    {
        return $status === 'registered' || $status === (in_array($country, ['BA', 'US'], true) ? 'not_registered' : 'small_business');
    }

    /**
     * Write down that $status follows $before from a day on. The day of the newest change again corrects
     * that one; an earlier day would rewrite what was already decided twice.
     *
     * @throws ValidationException
     */
    public function change(string $before, string $status, string $from, User $actor): void
    {
        $latest = VatStatusChange::query()->orderByDesc('valid_from')->first();
        if ($latest !== null && $from < $latest->valid_from->toDateString()) {
            throw ValidationException::withMessages(['vat_status_from' => __('invoices:errors.vat_status_order')]);
        }
        if ($latest?->valid_from->toDateString() === $from) {
            // Back to what was before: the change never happened.
            if ($latest->status_before === $status) {
                $latest->delete();
            }
        } else {
            VatStatusChange::query()->create(['valid_from' => $from, 'status_before' => $before, 'created_by' => $actor->id]);
        }
        unset($this->changes[$this->tenant->id()]);
    }

    /** @return list<array{from: string, before: string}> */
    private function changes(): array
    {
        return $this->changes[$this->tenant->id()] ??= array_values(VatStatusChange::query()->orderBy('valid_from')->get()
            ->map(fn (VatStatusChange $c): array => ['from' => $c->valid_from->toDateString(), 'before' => $c->status_before])->all());
    }
}

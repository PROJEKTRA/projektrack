<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Models\User;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer, prospect or partner of the tenant (S-0939).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $number
 * @property string $name
 * @property string|null $legal_name
 * @property string $kind
 * @property string $status
 * @property string $document_locale
 * @property string $currency
 * @property int $payment_days
 * @property string $einvoice_format
 * @property string $delivery_channel
 * @property string|null $leitweg_id
 * @property string|null $account_owner_id who is in charge of it (S-2002); gives no rights
 * @property string|null $logo_file_id
 * @property CarbonInterface|null $prospect_activity_on
 * @property CarbonInterface|null $prospect_keep_until
 * @property CarbonInterface|null $prospect_notified_on
 * @property CarbonInterface|null $prospect_erased_on
 */
#[Fillable(['number', 'name', 'legal_name', 'kind', 'status', 'document_locale', 'currency', 'payment_days', 'einvoice_format', 'leitweg_id', 'delivery_channel', 'account_owner_id'])]
class Company extends Model
{
    use BelongsToTenant, HasUlids;

    /** @var array<string, mixed> */
    protected $attributes = ['delivery_channel' => 'email'];

    public const array KINDS = ['customer', 'prospect', 'partner', 'supplier'];

    public const array STATUSES = ['active', 'archived'];

    public const array EINVOICE_FORMATS = ['pdf', 'zugferd', 'xrechnung_cii', 'xrechnung_ubl'];

    /** How invoices get to the client: by mail, in a portal of the client, on paper (S-1803). */
    public const array CHANNELS = ['email', 'portal', 'paper'];

    /** @return BelongsTo<User, $this> */
    public function accountOwner(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Customers whose person in charge has left: nobody is, until somebody else is named.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public static function left(Builder $query): Builder
    {
        return $query->whereNotNull('account_owner_id')->whereDoesntHave('accountOwner', fn (Builder $q) => $q->whereNull('deactivated_at'));
    }

    /** @return HasMany<CompanyTaxProfile, $this> */
    public function taxProfiles(): HasMany
    {
        return $this->hasMany(CompanyTaxProfile::class);
    }

    /** @return HasMany<CompanySite, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(CompanySite::class)->orderBy('name')->orderBy('id');
    }

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class)->orderBy('last_name')->orderBy('id');
    }

    protected function casts(): array
    {
        return ['payment_days' => 'integer', 'prospect_activity_on' => 'date', 'prospect_keep_until' => 'date', 'prospect_notified_on' => 'date', 'prospect_erased_on' => 'immutable_date'];
    }
}

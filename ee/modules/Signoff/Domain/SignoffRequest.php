<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One version of a service report a customer is asked to approve.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $report_id
 * @property string $status open, approved or withdrawn
 * @property string $requested_by
 */
#[Fillable(['report_id', 'status', 'requested_by'])]
class SignoffRequest extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return HasMany<SignoffEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SignoffEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<SignoffDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(SignoffDelivery::class)->orderBy('created_at')->orderBy('id');
    }

    protected static function booted(): void
    {
        static::updating(function (SignoffRequest $request): void {
            if ($request->getOriginal('status') === 'approved') {
                throw new LogicException('An approval of a customer does not change.');
            }
        });
        static::deleting(fn () => throw new LogicException('A request for approval is not deleted.'));
    }
}

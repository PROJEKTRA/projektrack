<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Notifications\InvitationLink;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ties an account of the portal to one customer (S-1893). Only an open and confirmed tie opens anything.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $company_id
 * @property string $contact_id
 * @property bool $sees_all all requests of the customer, or only the own (S-1971)
 * @property string|null $invited_by
 * @property CarbonInterface $invited_at
 * @property CarbonInterface|null $confirmed_at
 * @property CarbonInterface|null $closed_at
 * @property bool $barred its person was deactivated under Users: only who manages people brings them back
 * @property bool $second_step_declined
 */
#[Fillable(['user_id', 'company_id', 'contact_id', 'sees_all', 'invited_by', 'invited_at', 'confirmed_at', 'closed_at', 'barred', 'second_step_declined'])]
class PortalAccount extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** An invitation nobody accepted in time. A minute more: the link to set a password is made just after the invitation. */
    public function expired(): bool
    {
        return $this->confirmed_at === null && $this->invited_at->lt(now()->subDays(InvitationLink::DAYS)->subMinute());
    }

    protected function casts(): array
    {
        return ['sees_all' => 'boolean', 'barred' => 'boolean', 'second_step_declined' => 'boolean', 'invited_at' => 'datetime', 'confirmed_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}

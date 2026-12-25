<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Passkeys;

use App\Models\User;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passkeys\Passkey;

/**
 * A passkey of a person (S-1802): the public half, made for one address of the company.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $name
 * @property string $address
 * @property string $credential_id
 * @property string $credential_hash
 * @property array<string, mixed> $credential
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface|null $created_at
 */
class UserPasskey extends Passkey
{
    use BelongsToTenant, HasUlids;

    protected $table = 'passkeys';

    /** @var list<string> */
    protected $fillable = ['user_id', 'name', 'address', 'credential_id', 'credential_hash', 'credential', 'last_used_at'];

    /** @var list<string> */
    protected $appends = [];

    /** @var list<string> */
    protected $hidden = ['credential', 'credential_id', 'credential_hash'];

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Whether the store of the device may have copied it to other devices, as the device said when it was made. */
    public function copied(): bool
    {
        return ($this->credential['backupEligible'] ?? true) !== false;
    }
}

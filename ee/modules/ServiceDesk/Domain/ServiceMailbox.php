<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A mailbox whose mails become requests (S-1976).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $host
 * @property string $username
 * @property string $password encrypted, never shown again
 * @property string $address where customers write to
 * @property string|null $request_type_id
 * @property int $uid_validity
 * @property int $last_uid the newest mail read
 * @property CarbonInterface $reads_from
 * @property CarbonInterface|null $checked_at
 * @property string|null $error key of a string, null when the last check went well
 * @property CarbonInterface|null $failing_since
 * @property CarbonInterface|null $told_at
 * @property string|null $test_hash
 * @property CarbonInterface|null $test_sent_at
 * @property CarbonInterface|null $tested_at
 * @property string $set_up_by
 */
#[Fillable(['name', 'host', 'username', 'password', 'address', 'request_type_id', 'uid_validity', 'last_uid', 'reads_from', 'checked_at', 'error', 'failing_since', 'told_at', 'test_hash', 'test_sent_at', 'tested_at', 'set_up_by'])]
#[Hidden(['password', 'test_hash'])]
class ServiceMailbox extends Model
{
    use BelongsToTenant, HasUlids;

    /** Whether the test in both directions came back, is on its way, or did not arrive. */
    public function testState(): string
    {
        return match (true) {
            $this->test_sent_at === null => 'none',
            $this->tested_at !== null && $this->tested_at->gte($this->test_sent_at) => 'works',
            $this->test_sent_at->gt(now()->subMinutes(10)) => 'sent',
            default => 'late',
        };
    }

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'uid_validity' => 'integer', 'last_uid' => 'integer', 'reads_from' => 'datetime', 'checked_at' => 'datetime', 'failing_since' => 'datetime', 'told_at' => 'datetime', 'test_sent_at' => 'datetime', 'tested_at' => 'datetime'];
    }
}

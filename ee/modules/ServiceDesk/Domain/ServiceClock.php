<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the two clocks of a request (ADR-0007, point 13): what was used before it was started last, since when it
 * runs, and when it is due. Only Clocks changes it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string $service_hours_id
 * @property string $kind reply or solve
 * @property int|null $target_minutes null where the priority has no target
 * @property int $used_minutes before started_at
 * @property CarbonInterface|null $started_at null while it stands still
 * @property CarbonInterface|null $warn_at
 * @property CarbonInterface|null $due_at null while it stands still, and without a target
 * @property CarbonInterface|null $warned_at
 * @property CarbonInterface|null $missed_at the moment the time ran out; it stays
 * @property CarbonInterface|null $ended_at first reply or solution
 */
#[Fillable(['service_request_id', 'service_hours_id', 'kind', 'target_minutes', 'used_minutes', 'started_at', 'warn_at', 'due_at', 'warned_at', 'missed_at', 'ended_at'])]
class ServiceClock extends Model
{
    use BelongsToTenant, HasUlids;

    /** What is agreed with a customer. */
    public const array KINDS = ['reply', 'solve'];

    /** How long nobody has it: only rules hear of this one (S-1911). */
    public const string NOBODY = 'nobody';

    /** running, paused or ended */
    public function state(): string
    {
        return $this->ended_at !== null ? 'ended' : ($this->started_at === null ? 'paused' : 'running');
    }

    /** The moment the time ran out, also before the scheduler has come by. */
    public function missed(): ?CarbonInterface
    {
        return $this->missed_at ?? ($this->due_at !== null && $this->due_at < ServiceTime::whole(now()) ? $this->due_at : null);
    }

    protected function casts(): array
    {
        return ['target_minutes' => 'integer', 'used_minutes' => 'integer', 'started_at' => 'datetime', 'warn_at' => 'datetime', 'due_at' => 'datetime', 'warned_at' => 'datetime', 'missed_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}

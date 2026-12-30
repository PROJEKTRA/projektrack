<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * When the service works (S-1899).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $timezone
 * @property string $region of public holidays, "none" without
 * @property bool $company_days whether days on which the company is closed count as days off
 * @property list<list<array{0: int, 1: int}>> $week seven days, Monday first: from and to as minutes of the day
 * @property list<array{date: string, name: string, spans: list<array{0: int, 1: int}>}> $days own days; no hours for a day off
 */
#[Fillable(['name', 'timezone', 'region', 'company_days', 'week', 'days'])]
class ServiceHours extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_hours';

    protected function casts(): array
    {
        return ['company_days' => 'boolean', 'week' => 'array', 'days' => 'array'];
    }
}

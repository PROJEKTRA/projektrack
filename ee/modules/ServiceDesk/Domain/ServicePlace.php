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
 * Where the tasks for a customer go (S-1994), for all kinds of requests or for one.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $request_type_id empty for all kinds
 * @property string $project_id
 * @property string|null $work_package_id
 * @property CarbonInterface|null $told_at
 */
#[Fillable(['company_id', 'request_type_id', 'project_id', 'work_package_id', 'told_at'])]
class ServicePlace extends Model
{
    use BelongsToTenant, HasUlids;

    /** Where the requests of a customer go, by the kind before the place for all of them. */
    public static function of(ServiceRequest $request): ?self
    {
        $places = self::query()->where('company_id', $request->company_id)->whereIn('request_type_id', ['', (string) $request->request_type_id])->get()->keyBy('request_type_id');

        return $places->get((string) $request->request_type_id) ?? $places->get('');
    }

    protected function casts(): array
    {
        return ['told_at' => 'datetime'];
    }
}

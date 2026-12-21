<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One file of an approved report as it was rendered at the approval (S-0957).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_report_id
 * @property string $format
 * @property string $disk
 * @property string $path
 * @property string $sha256
 * @property int $size_bytes
 * @property bool $shows_budget printed the hour budget of a contract when it was rendered (BL-124)
 */
#[Fillable(['service_report_id', 'format', 'disk', 'path', 'sha256', 'size_bytes'])]
class ServiceReportFile extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Files of approved reports do not change.'));
        static::deleting(fn () => throw new LogicException('Files of approved reports are not deleted.'));
    }

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'shows_budget' => 'boolean'];
    }
}

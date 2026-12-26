<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One service report in one mail to one address (S-1837).
 *
 * @property string $id
 * @property string $mail_id the same for everything one customer got with one send
 * @property string $service_report_id
 * @property string $recipient
 * @property string $status queued, sent or failed
 * @property string $sent_by
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['mail_id', 'service_report_id', 'recipient', 'status', 'sent_by'])]
class ReportDelivery extends Model
{
    use BelongsToTenant, HasUlids;

    /** What replaces the address when the retention has passed (a reserved name, never delivered). */
    public const string ERASED = 'erased@erased.invalid';

    protected $table = 'service_report_deliveries';
}

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One mail of an approved status report to one address.
 *
 * @property string $id
 * @property string $report_id
 * @property string $recipient
 * @property string $status queued, sent or failed
 * @property string|null $note the sender's own words, text only
 * @property string $sent_by
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['report_id', 'recipient', 'status', 'note', 'sent_by'])]
class StatusReportDelivery extends Model
{
    use BelongsToTenant, HasUlids;

    /** What replaces the address of a recipient when the retention has passed (a reserved name, never delivered). */
    public const string ERASED = 'erased@erased.invalid';

    protected $table = 'project_status_report_deliveries';
}

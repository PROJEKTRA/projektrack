<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use Modules\Projects\Domain\Project;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Signoff\Domain\SignoffEvent;
use Modules\Signoff\Domain\SignoffRequest;

/* For tests/Feature/Privacy/PersonDataTest.php (S-1765, S-1766). */
return [
    'write' => function (User $person, User $admin): void {
        $report = ServiceReport::query()->create(['number' => 'SR-2026-0001', 'version' => 1, 'project_id' => Project::query()->firstOrFail()->id, 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'locale' => 'en', 'with_amounts' => false, 'snapshot' => '{}', 'content_hash' => str_repeat('a', 64), 'created_by' => $admin->id]);
        $request = SignoffRequest::query()->create(['report_id' => $report->id, 'status' => 'open', 'requested_by' => $person->id]);
        SignoffEvent::query()->create(['signoff_request_id' => $request->id, 'kind' => 'requested', 'name' => $person->name, 'user_id' => $person->id, 'content_hash' => str_repeat('a', 64), 'occurred_at' => now()]);
    },
    'check' => function (array $files): void {
        expect($files)->toHaveKey('signoff.json');
    },
];

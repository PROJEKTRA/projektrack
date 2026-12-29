<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use Modules\Crm\Domain\Company;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

/* For tests/Feature/Privacy/PersonDataTest.php (S-1765, S-1766). */
return [
    'write' => function (User $person, User $admin): void {
        $request = ServiceRequest::query()->create(['number' => 1, 'company_id' => Company::query()->firstOrFail()->id, 'subject' => 'Printer does not print', 'channel' => 'portal', 'public_status' => 'received', 'arrived_at' => now()]);
        ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => 'staff', 'author_id' => $person->id, 'body' => 'We come at 10:00', 'written_at' => now()]);
    },
    'check' => function (array $files): void {
        expect($files['servicedesk.json']['messages'][0]['text'])->toBe('We come at 10:00');
    },
];

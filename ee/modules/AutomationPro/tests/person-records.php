<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Vote;

/* For tests/Feature/Privacy/PersonDataTest.php (S-1765, S-1766). */
return [
    'write' => function (User $person, User $admin): void {
        Approval::query()->create(['subject' => "May {$person->name} go?", 'detail' => "Ask {$person->email}", 'asked_by' => $admin->id, 'everybody' => false, 'status' => 'approved', 'due_at' => now()]);
        $approval = Approval::query()->create(['subject' => 'Holiday sale', 'asked_by' => $admin->id, 'everybody' => false, 'status' => 'approved', 'due_at' => now()]);
        Vote::query()->create(['user_id' => $person->id, 'approved' => true, 'comment' => 'Fine', 'decided_at' => now(), 'approval_id' => $approval->id]);
    },
    'check' => function (array $files): void {
        expect($files['approvals.json']['answers'][0]['text'])->toBe('Fine');
    },
];

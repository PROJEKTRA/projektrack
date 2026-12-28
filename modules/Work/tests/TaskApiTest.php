<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-1869: watching a task, changing a comment and reading a file by API.
 */
beforeEach(function () {
    app(TenantModules::class)->enable('work');
    Storage::fake('local');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->selma = tkPerson('Selma', true);
    $this->emir = tkPerson('Emir', true);
    $this->stranger = tkPerson('Stranger', false);
    $this->task = app(Issues::class)->create($this->project->id, ['title' => 'Renew the certificate', 'issue_type_id' => array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id], [], $this->selma);
});

function tkPerson(string $name, bool $in): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', 'employee')->firstOrFail());
    $tokens = Role::query()->where('key', 'tk_tokens')->first() ?? Role::query()->create(['key' => 'tk_tokens', 'name' => 'Tokens', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($tokens, ['core.api_tokens.manage'], $user);
    app(RoleManager::class)->assign($user, $tokens);
    if ($in) {
        ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user->fresh() ?? $user;
}

/** @param list<string> $scopes */
function tkToken(User $by, array $scopes = ['work:read', 'work:write']): array
{
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($by, 't', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

it('watches a task and stops watching it (S-1869)', function () {
    $emir = tkToken($this->emir);
    foreach ([true, false] as $on) {
        $this->putJson("/api/v1/tasks/{$this->task->id}/watch", ['watching' => $on], $emir)->assertOk()->assertExactJson(['done' => true]);
        expect(in_array($this->emir->id, app(Issues::class)->watchers($this->task), true))->toBe($on);
    }
    $this->putJson("/api/v1/tasks/{$this->task->id}/watch", [], $emir)->assertUnprocessable();
    $this->putJson("/api/v1/tasks/{$this->task->id}/watch", ['watching' => true], tkToken($this->stranger))->assertNotFound();
});

it('changes an own comment and none of somebody else (S-1869)', function () {
    $comment = app(Issues::class)->comment($this->task, 'Wait for the customer', $this->emir);
    $this->putJson("/api/v1/tasks/{$this->task->id}/comments/{$comment->id}", ['body' => 'The customer answered'], tkToken($this->emir))->assertOk();
    expect(IssueComment::query()->findOrFail($comment->id)->body)->toBe('The customer answered');
    $this->putJson("/api/v1/tasks/{$this->task->id}/comments/{$comment->id}", ['body' => 'Mine'], tkToken($this->selma))->assertForbidden();
    // A comment is found at its own task only.
    $other = app(Issues::class)->create($this->project->id, ['title' => 'Other', 'issue_type_id' => $this->task->issue_type_id], [], $this->selma);
    $this->putJson("/api/v1/tasks/{$other->id}/comments/{$comment->id}", ['body' => 'x'], tkToken($this->emir))->assertNotFound();
    expect(IssueComment::query()->findOrFail($comment->id)->body)->toBe('The customer answered');
});

it('gives a file of a task only to who sees the task, and none the scan has locked (S-1869)', function () {
    $file = app(Issues::class)->attach($this->task, UploadedFile::fake()->createWithContent('notes.txt', 'Renew by Friday'), $this->selma);
    $read = fn (array $token, string $task = '') => $this->get('/api/v1/tasks/'.($task ?: $this->task->id)."/files/{$file->id}", $token);
    $answer = $read(tkToken($this->emir, ['work:read']))->assertOk()->assertDownload('notes.txt');
    expect($answer->streamedContent())->toBe('Renew by Friday');
    $read(tkToken($this->stranger))->assertNotFound();
    $read(tkToken($this->emir, ['work:write']))->assertForbidden();
    $other = app(Issues::class)->create($this->project->id, ['title' => 'Other', 'issue_type_id' => $this->task->issue_type_id], [], $this->selma);
    $read(tkToken($this->emir), $other->id)->assertNotFound();
    StoredFile::query()->findOrFail($file->file_id)->update(['scan_status' => 'infected']);
    $read(tkToken($this->emir))->assertForbidden();
    expect(Issue::query()->count())->toBe(2);
});

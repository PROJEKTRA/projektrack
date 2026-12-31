<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\I18n\Strings;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request of a customer (ADR-0012): what the customer sees of it. The work itself is a task of the module Work.
 *
 * @property string $id
 * @property string $tenant_id
 * @property int $number
 * @property string $company_id
 * @property string|null $contact_id
 * @property string|null $requester_id
 * @property string|null $requester_name only of somebody without an account
 * @property string|null $requester_email of who wrote by mail
 * @property string|null $mailbox_id it came through
 * @property string|null $request_type_id
 * @property bool $only_requester
 * @property string $subject
 * @property list<array{label: string, value: string, field_id: string|null, raw: mixed}>|null $answers questions in the words of then; field_id and raw fill an own field of the task
 * @property string $channel how it came: one of CHANNELS
 * @property string $public_status
 * @property string|null $issue_id
 * @property string|null $project_id of the task
 * @property bool $task_gone
 * @property string|null $entered_by
 * @property CarbonInterface $arrived_at
 * @property CarbonInterface|null $solved_at
 * @property CarbonInterface|null $mails_paused_until no automatic mail before then
 * @property CarbonInterface|null $said_solved_at the customer said so, and the workflow asks staff for something first (S-1996)
 * @property CarbonInterface|null $rule_closed_at when a rule closed it because the customer was quiet (S-2003)
 * @property string|null $follows_id the closed request this one is about
 * @property string|null $sent_key
 * @property string|null $contract_id of the package of its task, when it was put there
 * @property string|null $service_queue_id the queue it was handed to (S-1911)
 * @property Agreement|null $agreement the targets it arrived with (S-1899)
 *
 * @phpstan-import-type Agreement from Targets
 */
#[Fillable(['number', 'company_id', 'contact_id', 'requester_id', 'requester_name', 'requester_email', 'mailbox_id', 'request_type_id', 'only_requester', 'subject', 'answers', 'channel', 'public_status', 'issue_id', 'project_id', 'task_gone', 'entered_by', 'arrived_at', 'solved_at', 'mails_paused_until', 'sent_key', 'agreement', 'said_solved_at', 'rule_closed_at', 'follows_id', 'contract_id', 'service_queue_id'])]
class ServiceRequest extends Model
{
    use BelongsToTenant, HasUlids;

    /** How a request came. */
    public const array CHANNELS = ['portal', 'mail', self::API, ...self::ENTERED];

    /** A program reported it (S-1991). */
    public const string API = 'api';

    /** How staff heard of one they enter themselves (S-1972). */
    public const array ENTERED = ['phone', 'on_site', 'other'];

    public const array STATUSES = ['received', 'in_work', 'waiting', 'solved'];

    /** What customer and company call it. */
    public function label(): string
    {
        return "R-{$this->number}";
    }

    /** Words in place of the subject that tell nothing of it, in the language of the company. */
    public function neutral(): string
    {
        return app(Strings::class)->get('servicedesk:neutral_subject', ['number' => $this->label()], app(TenantContext::class)->current()->default_locale);
    }

    /** Without a task it waits for a person to place it. */
    public function unplaced(): bool
    {
        return $this->issue_id === null || $this->task_gone;
    }

    /** @return HasMany<ServiceMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ServiceMessage::class)->orderBy('written_at')->orderBy('id');
    }

    protected function casts(): array
    {
        return ['number' => 'integer', 'only_requester' => 'boolean', 'answers' => 'array', 'agreement' => 'array', 'task_gone' => 'boolean', 'arrived_at' => 'datetime', 'solved_at' => 'datetime', 'said_solved_at' => 'datetime', 'rule_closed_at' => 'datetime', 'mails_paused_until' => 'datetime'];
    }
}

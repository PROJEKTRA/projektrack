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
 * What AI proposed for a request, and what came of it (S-1913). The last one of a request counts.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string $ai_request_id in the log of AI
 * @property string|null $rule_id the rule that asked; null when a person did
 * @property string|null $rule its name then
 * @property string $state
 * @property string|null $request_type_id
 * @property string|null $service_queue_id
 * @property string|null $priority
 * @property list<string> $unsure what AI was asked for and gave no answer to
 * @property string|null $reason one sentence of AI, made of words of the customer: it goes with them
 * @property array<string, string>|null $set by part
 * @property array<string, string|null>|null $before what stood there, by part
 * @property string|null $decided_by
 */
#[Fillable(['service_request_id', 'ai_request_id', 'rule_id', 'rule', 'state', 'request_type_id', 'service_queue_id', 'priority', 'unsure', 'reason', 'set', 'before', 'decided_by'])]
class Sorting extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_sortings';

    /** Waits for a person. */
    public const string PROPOSED = 'proposed';

    /** Set by itself for a rule; nobody has looked at it yet. */
    public const string SET = 'set';

    public const string ACCEPTED = 'accepted';

    public const string CHANGED = 'changed';

    public const string DISMISSED = 'dismissed';

    public const string UNDONE = 'undone';

    /** AI was not sure of anything. */
    public const string EMPTY = 'empty';

    /** Values of it stand in the request. */
    public const array STANDS = [self::SET, self::ACCEPTED, self::CHANGED];

    protected function casts(): array
    {
        return ['unsure' => 'array', 'set' => 'array', 'before' => 'array'];
    }

    /** @return array{kind: string|null, queue: string|null, priority: string|null} */
    public function proposed(): array
    {
        return ['kind' => $this->request_type_id, 'queue' => $this->service_queue_id, 'priority' => $this->priority];
    }

    /** The words of AI go with those they were made of. */
    public static function forget(string $requestId): void
    {
        self::query()->where('service_request_id', $requestId)->update(['reason' => null]);
    }
}

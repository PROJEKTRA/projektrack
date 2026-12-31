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
 * What a company set for its service desk, and the number of its next request.
 *
 * @property string $id
 * @property string $tenant_id
 * @property int $next_number
 * @property int $reopen_days after closing, in which a customer can open a request again; 0 for never
 * @property int $limit_requests of one account in an hour
 * @property int $limit_messages of one account, or one sender by mail, in an hour
 * @property int $limit_sender new requests of one sender by mail in 24 hours
 * @property int $limit_mails that go on by themselves in 24 hours, of all senders
 * @property bool $rules_close whether rules may close requests of customers who do not answer (S-2003)
 * @property CarbonInterface|null $ratings_since contacts are asked how satisfied they are about what was closed since then; null for off (S-1906)
 * @property list<string>|null $rating_kinds only for these kinds of requests; null for all
 * @property string $staff_names team, first or full: what customers read as the name of who answers
 * @property bool $shows_owner customers read who is in charge of them (S-2002), unless staff is only the team
 * @property bool $deputies_take deputies of who is away take over requests (S-1914)
 * @property array<string, string>|null $welcome text by language
 * @property array<string, string>|null $ai_note what customers read about AI and their data, by language (S-1913)
 */
#[Fillable(['next_number', 'staff_names', 'shows_owner', 'deputies_take', 'rules_close', 'ratings_since', 'rating_kinds', 'welcome', 'ai_note', 'reopen_days', ...self::LIMITS])]
class DeskSettings extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_desk_settings';

    public const array STAFF_NAMES = ['team', 'first', 'full'];

    /** Requests of customers start here: a small number would tell how many there were. */
    public const int FIRST_NUMBER = 1001;

    /** The limits and the most each can be set to (S-1992). */
    public const array MOST = ['limit_requests' => 1000, 'limit_messages' => 1000, 'limit_sender' => 1000, 'limit_mails' => 10_000];

    public const array LIMITS = ['limit_requests', 'limit_messages', 'limit_sender', 'limit_mails'];

    /** @var array<string, mixed> */
    protected $attributes = ['next_number' => self::FIRST_NUMBER, 'staff_names' => 'team', 'shows_owner' => false, 'deputies_take' => false, 'rules_close' => false, 'reopen_days' => 14, 'limit_requests' => 10, 'limit_messages' => 60, 'limit_sender' => 20, 'limit_mails' => 500];

    protected function casts(): array
    {
        return ['next_number' => 'integer', 'reopen_days' => 'integer', 'limit_requests' => 'integer', 'limit_messages' => 'integer', 'limit_sender' => 'integer', 'limit_mails' => 'integer', 'shows_owner' => 'boolean', 'deputies_take' => 'boolean', 'rules_close' => 'boolean', 'ratings_since' => 'datetime', 'rating_kinds' => 'array', 'welcome' => 'array', 'ai_note' => 'array'];
    }
}

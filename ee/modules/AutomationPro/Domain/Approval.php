<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\SharedLinks\SharedLinks;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A question a rule asks people before it goes on, in one step or in several (S-1909).
 * Of a step that asks a customer, "to" holds their contacts and "text" what they are asked (S-2000).
 *
 * @phpstan-type Step array{name: string, ask: 'team'|'customer', who: list<string>, everybody: bool, days: int, to: list<string>, text: string, out?: list<string>}
 *
 * @property string $id
 * @property string $subject
 * @property string|null $detail what AI wrote and what is sent after a yes, to be read before
 * @property string|null $link where the thing it is about is shown
 * @property string $asked_by owner of the rule
 * @property string|null $project_id project of the rule that asked
 * @property string|null $about trigger and item the rule that asked started on
 * @property bool $by_ai the subject may hold words AI wrote
 * @property bool $everybody every person of the step has to say yes, not just one
 * @property int $attempt it began anew when what would be sent had changed
 * @property int $position the step that waits, from 1
 * @property list<Step>|null $plan null for one step
 * @property string|null $sends_hash what would go out after a yes
 * @property string|null $item_type module of the item the rule is about
 * @property string|null $item_id
 * @property string|null $started_by who set the rule off
 * @property string|null $written_by who wrote the rule
 * @property string|null $why it stopped without an answer
 * @property 'open'|'approved'|'refused'|'expired'|'stopped' $status
 * @property CarbonInterface $due_at of the step that waits
 * @property CarbonInterface $created_at
 * @property-read Collection<int, Vote> $votes
 */
#[Fillable(['subject', 'detail', 'link', 'asked_by', 'project_id', 'about', 'by_ai', 'everybody', 'status', 'due_at', 'attempt', 'position', 'plan', 'sends_hash', 'item_type', 'item_id', 'started_by', 'written_by', 'why'])]
class Approval extends Model
{
    use BelongsToTenant, HasUlids;

    /** Days after the answer; what was decided stays in the audit log. */
    public const int KEEP_DAYS = 365;

    protected $table = 'automation_approvals';

    /** Those that were answered long ago, or never and could not be any more, with their votes. */
    public static function prune(): int
    {
        $before = now()->subDays(self::KEEP_DAYS);
        $old = self::query()->where(fn (Builder $q) => $q->where(fn (Builder $d) => $d->where('status', '!=', 'open')->where('updated_at', '<', $before))->orWhere('due_at', '<', $before));
        // What customers were asked and said goes with them; a link to nothing stays with nobody's address (S-2000).
        $links = app(SharedLinks::class);
        foreach (Question::query()->whereIn('approval_id', (clone $old)->select('id'))->lazyById(200) as $question) {
            $links->revokeAllFor(CustomerLink::TYPE, $question->id);
            $links->forgetRecipients(CustomerLink::TYPE, $question->id);
        }

        return $old->toBase()->delete();
    }

    /** @return HasMany<Vote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class, 'approval_id')->orderBy('id');
    }

    /** @return HasMany<Vote, $this> of the step that waits */
    public function turn(): HasMany
    {
        return $this->votes()->where('attempt', $this->attempt)->where('position', $this->position);
    }

    /** Whether the step that waits asks a customer (S-2000). */
    public function asksCustomer(): bool
    {
        return ($this->plan[$this->position - 1]['ask'] ?? 'team') === 'customer';
    }

    public function waits(): bool
    {
        return $this->status === 'open' && $this->due_at->isFuture();
    }

    /** Hash of what a person is shown and answers. */
    public function shown(): string
    {
        return hash('sha256', json_encode([$this->subject, $this->detail], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** What a page sends back with an answer, so that nobody says yes to a step or a text they have not seen. */
    public function seen(): string
    {
        return "{$this->attempt}-{$this->position}-{$this->shown()}";
    }

    protected function casts(): array
    {
        return ['everybody' => 'boolean', 'by_ai' => 'boolean', 'due_at' => 'datetime', 'attempt' => 'integer', 'position' => 'integer', 'plan' => 'encrypted:array'];
    }
}

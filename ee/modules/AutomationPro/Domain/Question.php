<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What a contact of a customer is asked in a step of an approval (S-2000). An answer never changes: it is a
 * declaration of the customer, kept with exactly what was shown.
 *
 * @phpstan-type Shown array{seller: string, text: string, until: string, note: string, portal_note: string}
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $approval_id
 * @property int $attempt
 * @property int $position step of the approval
 * @property string $company_id
 * @property string $contact_id
 * @property string $contact_name
 * @property string $recipient address in small letters
 * @property string $locale
 * @property Shown $shown
 * @property string $shown_hash
 * @property 'queued'|'sent'|'failed' $mail_status
 * @property bool|null $approved null until the contact answers
 * @property string|null $name as typed behind the link, or of the account
 * @property string|null $comment
 * @property 'link'|'portal'|null $via
 * @property string|null $shared_link_id the link that was answered
 * @property string|null $ip_prefix
 * @property string|null $browser
 * @property CarbonInterface|null $decided_at
 * @property CarbonInterface|null $ended_at the contact is gone, so nobody can answer any more
 * @property CarbonInterface|null $created_at
 * @property-read Approval $approval
 */
#[Fillable(['approval_id', 'attempt', 'position', 'company_id', 'contact_id', 'contact_name', 'recipient', 'locale', 'shown', 'shown_hash', 'mail_status', 'approved', 'name', 'comment', 'via', 'shared_link_id', 'ip_prefix', 'browser', 'decided_at', 'ended_at'])]
class Question extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_questions';

    /** @return BelongsTo<Approval, $this> */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }

    /** @param Shown $shown */
    public static function hash(array $shown): string
    {
        return hash('sha256', json_encode($shown, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    protected static function booted(): void
    {
        static::updating(function (Question $question): void {
            if ($question->getOriginal('approved') !== null) {
                throw new LogicException('An answer of a customer never changes.');
            }
        });
    }

    protected function casts(): array
    {
        return ['attempt' => 'integer', 'position' => 'integer', 'shown' => 'encrypted:array', 'approved' => 'boolean', 'comment' => 'encrypted', 'decided_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}

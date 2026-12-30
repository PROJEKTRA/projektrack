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
 * The question to a contact how satisfied they are with one closing of a request, and the answer (S-1906). It is about
 * the request, never about who worked on it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string|null $service_mail_id the mail with the question; none for who takes no mails and reads it in the portal
 * @property string|null $contact_id
 * @property string|null $user_id the account that was asked: no colleague sees or gives this answer
 * @property string $email who was asked, in small letters
 * @property CarbonInterface $closed_at
 * @property string|null $reason why nobody was asked: one of REASONS
 * @property CarbonInterface|null $asked_at
 * @property int|null $score 1 to 5
 * @property string|null $comment
 * @property CarbonInterface|null $answered_at
 */
#[Fillable(['service_request_id', 'service_mail_id', 'contact_id', 'user_id', 'email', 'closed_at', 'reason', 'asked_at', 'score', 'comment', 'answered_at'])]
class ServiceRating extends Model
{
    use BelongsToTenant, HasUlids;

    public const array REASONS = ['nobody', 'unwanted', 'recent'];

    /** Days in which the answer can be given and changed. */
    public const int DAYS = 14;

    public function until(): ?CarbonInterface
    {
        return $this->asked_at?->toImmutable()->addDays(self::DAYS);
    }

    public function open(): bool
    {
        return $this->until()?->isFuture() === true;
    }

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'asked_at' => 'datetime', 'score' => 'integer', 'answered_at' => 'datetime'];
    }
}

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Privacy\OneAddress;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Mails of this address, or of all unknown senders of this domain, go to spam (S-1977).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $email
 * @property string|null $domain with everything below it
 * @property string $blocked_by
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['email', 'domain', 'blocked_by'])]
class BlockedSender extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_blocked_senders';

    public static function domainOf(string $email): string
    {
        return mb_strtolower(substr((string) strrchr($email, '@'), 1));
    }

    /** @param bool $known somebody of a customer: only the address itself is blocked, never by the domain of colleagues */
    public static function blocks(string $email, bool $known): bool
    {
        $domains = [];
        for ($domain = $known ? '' : self::domainOf($email); $domain !== ''; $domain = substr((string) strstr($domain, '.'), 1)) {
            $domains[] = $domain;
        }

        // An address or a domain that only looks alike is somebody else, also for a database that takes é for e.
        return OneAddress::rows(self::query(), 'email', $email)->isNotEmpty()
            || self::query()->whereIn('domain', $domains)->pluck('domain')->contains(fn (mixed $d): bool => in_array($d, $domains, true));
    }
}

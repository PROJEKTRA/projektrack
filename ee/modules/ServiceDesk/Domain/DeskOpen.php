<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Licensing\EditionGate;
use App\Modules\Edition;
use App\Modules\LeavingNote;
use Closure;

/** Whether something new can be written in the service desk (S-1998). Without a license everything can still be read. */
final class DeskOpen implements LeavingNote
{
    private bool $quiet = false;

    public function __construct(private readonly EditionGate $editions) {}

    public function writes(): bool
    {
        return $this->editions->allows(Edition::Business);
    }

    /**
     * What is found out now is stored, and nobody hears of it: it happened while the module was off.
     *
     * @param  Closure(): void  $do
     */
    public function quietly(Closure $do): void
    {
        $this->quiet = true;
        try {
            $do();
        } finally {
            $this->quiet = false;
        }
    }

    /** Whether staff hear of targets: not of those that ran out while nobody could answer. */
    public function tells(): bool
    {
        return ! $this->quiet && $this->writes();
    }

    public function module(): string
    {
        return 'servicedesk';
    }

    public function text(): ?string
    {
        $requests = ServiceRequest::query()->where('public_status', '!=', 'solved')->count();
        $accounts = PortalAccount::query()->whereNull('closed_at')->count();

        return $requests + $accounts === 0 ? null : (string) __('servicedesk:leaving', ['requests' => $requests, 'accounts' => $accounts]);
    }
}

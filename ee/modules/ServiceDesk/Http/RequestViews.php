<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use Modules\ServiceDesk\Domain\RequestFilter;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\Work\Contracts\Tasks;

/** The list of requests under a name (S-1979). */
final class RequestViews extends ListSource
{
    public function __construct(private readonly RequestFilter $filter, private readonly RequestReader $reader, private readonly Tasks $tasks) {}

    public function list(): string
    {
        return 'requests';
    }

    public function module(): string
    {
        return 'servicedesk';
    }

    public function scope(): string
    {
        return 'servicedesk:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && $user->can(RequestReader::VIEW);
    }

    /** @return array<string, string> */
    public function fit(array $given, User $user, string $of): array
    {
        $kept = array_filter(self::keeping($given, $this->filter->listRules()), is_string(...));
        if (isset($kept['project_id']) && ! $this->tasks->may($user, 'work.view', $kept['project_id'])) {
            unset($kept['project_id']);
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('service_desk.index', $address, false);
    }

    public function count(array $address, User $user): int
    {
        return $this->filter->apply($this->reader->seen($user), array_filter($address, is_string(...)), $user)->count();
    }
}

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use Modules\ServiceDesk\Domain\RequestFilter;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\ServiceRequest;

/** Requests of customers in the search of the program (S-1979): by number, customer, who asked, or a word in it. */
final class RequestSearchSource implements SearchSource
{
    public function __construct(private readonly RequestReader $reader, private readonly RequestFilter $filter) {}

    public function key(): string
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

    public function label(): string
    {
        return 'servicedesk:requests';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (! $user->can(RequestReader::VIEW)) {
            return [];
        }
        $query = $this->filter->apply($this->reader->seen($user), ['q' => $term], $user);

        // The one with this number stands first, whatever else holds it.
        return array_values($query->orderByRaw('case when number = ? then 0 else 1 end', [RequestFilter::number($term) ?? 0])->orderByDesc('arrived_at')->orderByDesc('number')->limit($limit)->get()
            ->map(fn (ServiceRequest $r): SearchHit => new SearchHit($r->id, $r->subject, $r->label(), route('service_desk.show', $r->id, false)))->all());
    }
}

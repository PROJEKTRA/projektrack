<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Authorization\PortalGate;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Staff have no portal: whoever works with requests is led to them (S-1970), for everybody else there is nothing here. */
final readonly class LeadStaffToDesk
{
    public function __construct(private PortalGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $this->gate->visitor($request) === null && $user->can('servicedesk.view_queues')) {
            return to_route('service_desk.index');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}

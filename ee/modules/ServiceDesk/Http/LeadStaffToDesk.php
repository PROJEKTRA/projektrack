<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Authorization\Permissions;
use App\Authorization\PortalGate;
use App\Authorization\Preview;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Modules\ServiceDesk\Domain\RequestReader;
use Symfony\Component\HttpFoundation\Response;

/** Staff have no portal: whoever works with requests is led to them (S-1970), for everybody else there is nothing here. */
final readonly class LeadStaffToDesk
{
    public function __construct(private PortalGate $gate, private Permissions $permissions, private Preview $preview) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $visitor = $this->gate->visitor($request);
        // Who looks at the portal as a contact reads requests: that takes the rights to see and to place them, of the own roles.
        if ($user instanceof User && $visitor !== null && ! $visitor->is($user) && array_diff([RequestReader::VIEW, RequestReader::AGENT], $this->permissions->ofRoles($user)) !== []) {
            // The look ends, or every page would answer 404 from now on.
            $this->preview->end($request->session(), $user);
            abort(404);
        }
        if ($user instanceof User && $visitor === null && $user->can(RequestReader::VIEW)) {
            return to_route('service_desk.index');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}

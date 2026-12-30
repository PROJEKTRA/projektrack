<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/**
 * Requests opened, closed and opened again in the history of a client (S-1916). It starts from what the person sees
 * in the lists of requests; a private one is named by its number only, as on its task and beside its time.
 */
final readonly class RequestsInHistory implements ClientEvents
{
    public function __construct(private TenantContext $tenant, private RequestReader $reader) {}

    public function module(): string
    {
        return 'servicedesk';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! $user->can(RequestReader::VIEW)) {
            return null;
        }
        $seen = $this->reader->seen($user)->where('company_id', $companyId);
        $steps = [];
        // Plain rows, not models: a customer can have thousands.
        foreach (ServiceEvent::query()->where('kind', 'public_status')->whereIn('service_request_id', (clone $seen)->select('id'))->orderBy('happened_at')->orderBy('id')->toBase()->get(['service_request_id', 'data', 'happened_at']) as $step) {
            if (is_string($step->service_request_id) && is_string($step->data) && is_string($step->happened_at)) {
                $data = json_decode($step->data, true);
                $steps[$step->service_request_id][] = [is_array($data) ? $data['to'] ?? '' : '', $step->happened_at];
            }
        }
        $zone = $this->tenant->current()->timezone;
        $events = [];
        foreach ($seen->get(['id', 'number', 'subject', 'only_requester', 'public_status', 'arrived_at', 'solved_at']) as $r) {
            $label = $r->label();
            // The words of an erased one are its number already.
            $bare = $r->only_requester || (str_contains($r->subject, $label) && $r->subject === $r->neutral());
            $args = ['number' => $label, 'named' => $bare ? 'no' : 'yes', 'title' => $bare ? '' : $r->subject];
            $happened = [['opened', $r->arrived_at->utc()->toDateTimeString()]];
            $closed = false;
            foreach ($steps[$r->id] ?? [] as [$to, $at]) {
                if ($closed !== ($to === 'solved')) {
                    $closed = ! $closed;
                    $happened[] = [$closed ? 'closed' : 'reopened', $at];
                }
            }
            // Put into a project whose tasks begin as solved: no step was written for that.
            if (! $closed && $r->public_status === 'solved' && $r->solved_at !== null) {
                $happened[] = ['closed', $r->solved_at->utc()->toDateTimeString()];
            }
            foreach ($happened as $i => [$what, $at]) {
                [$day, $order] = ClientEvent::at($at, $zone);
                // Two steps within one second keep their order.
                $events[] = new ClientEvent($day, sprintf('%s %05d', $order, $i), "servicedesk:client_event.{$what}", $args, 'service_desk.show', [$r->id]);
            }
        }

        // The kind is offered only where there is one, so nobody learns of those they may not see.
        return $events === [] ? null : $events;
    }
}

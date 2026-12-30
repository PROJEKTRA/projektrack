<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Integrations\WebhookEvents;
use App\Integrations\Webhooks;
use App\Models\User;

/**
 * What webhooks tell of requests (S-1991): number and kind of event, and of an answer to the customer its text.
 * Nothing of a private request, and nothing of a note inside.
 */
final readonly class RequestHooks implements WebhookEvents
{
    private const string REPLIED = 'servicedesk.replied';

    public function __construct(private Webhooks $webhooks, private DeskOpen $open) {}

    public function module(): string
    {
        return 'servicedesk';
    }

    public function events(): array
    {
        return ['servicedesk.arrived' => 'servicedesk:hook.arrived', self::REPLIED => 'servicedesk:hook.replied', 'servicedesk.solved' => 'servicedesk:hook.solved', 'servicedesk.target_missed' => 'servicedesk:hook.target_missed'];
    }

    /**
     * What was written into the history, if others are told of it.
     *
     * @param  array<string, string|int|bool|null>  $data
     */
    public function noted(ServiceRequest $request, string $kind, ?User $actor, array $data): void
    {
        match (true) {
            $kind === 'arrived' => $this->tell('servicedesk.arrived', $request, $actor, ['channel' => $request->channel]),
            $kind === 'public_status' && ($data['to'] ?? null) === 'solved' => $this->tell('servicedesk.solved', $request, $actor),
            // As with people: not of those that ran out while nobody could answer.
            $kind === 'target_missed' && $this->open->tells() => $this->tell('servicedesk.target_missed', $request, $actor, ['target' => (string) ($data['target'] ?? '')]),
            default => null,
        };
    }

    public function replied(ServiceRequest $request, ServiceMessage $message, User $actor): void
    {
        $this->tell(self::REPLIED, $request, $actor, ['message' => $message->id, 'text' => (string) $message->body]);
    }

    /** The text of a message was removed: it goes from the calls that are kept, and one that waits is not made. */
    public function forget(ServiceMessage $message): void
    {
        $this->webhooks->forget(self::REPLIED, $message->id);
    }

    /** @param array<string, string> $details */
    private function tell(string $event, ServiceRequest $request, ?User $actor, array $details = []): void
    {
        if ($request->only_requester) {
            return;
        }
        $this->webhooks->tell($event, [
            'item' => ['id' => $request->id, 'url' => route('service_desk.show', $request->id)],
            'project' => $request->project_id, 'actor' => $actor?->id, 'details' => ['number' => $request->label(), ...$details],
        ]);
    }
}

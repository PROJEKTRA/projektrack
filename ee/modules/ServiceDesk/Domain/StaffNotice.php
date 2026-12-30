<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Notifications\AppNotice;

/** Tells somebody of the company about a request, without its texts. */
class StaffNotice extends AppNotice
{
    /**
     * @param  string|null  $requestId  null for a summary of several
     * @param  array<string, scalar>  $arguments
     * @param  string  $list  the list a summary leads to
     */
    public function __construct(private readonly string $kind, private readonly ?string $requestId, private readonly array $arguments, private readonly string $list = 'queue=open') {}

    public function type(): string
    {
        // Kinds that are one choice in the settings of a person.
        return match (true) {
            str_starts_with($this->kind, 'target_') => 'servicedesk.target',
            $this->kind === 'rated', str_starts_with($this->kind, 'said_') => 'servicedesk.answered',
            in_array($this->kind, ['covering', 'uncovered'], true) => 'servicedesk.cover',
            str_starts_with($this->kind, 'nobody_free') => 'servicedesk.nobody_free',
            default => "servicedesk.{$this->kind}",
        };
    }

    public function message(): string
    {
        return "servicedesk:notice.{$this->kind}";
    }

    public function arguments(): array
    {
        return $this->arguments;
    }

    public function url(): string
    {
        return $this->requestId === null ? "/service-desk?{$this->list}" : "/service-desk/requests/{$this->requestId}";
    }

    public function subject(): ?array
    {
        return $this->requestId === null ? null : ['service_requests', $this->requestId];
    }
}

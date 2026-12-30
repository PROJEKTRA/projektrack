<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Notifications\AppNotice;

/** Tells a person of the company who suggested an idea or voted for it what became of it (S-2072). */
class IdeaNotice extends AppNotice
{
    public function __construct(private readonly string $productId, private readonly string $ideaId, private readonly string $title, private readonly string $state, private readonly string $actor) {}

    public function type(): string
    {
        return 'product.idea_answered';
    }

    public function message(): string
    {
        return "product:notice.idea.{$this->state}";
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['title' => $this->title, 'name' => $this->actor];
    }

    public function url(): string
    {
        return "/products/{$this->productId}/ideas/{$this->ideaId}";
    }

    /** @return array{0: string, 1: string} */
    public function subject(): array
    {
        return ['product_ideas', $this->ideaId];
    }
}

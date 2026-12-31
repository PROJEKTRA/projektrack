<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinkRecipients;
use App\SharedLinks\SharedLinkTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** The roadmap behind a link (S-1937). It is only read; tokens, end, password and log are those of every link. */
final class RoadmapLink implements SharedLinkRecipients, SharedLinkTarget
{
    public const string TYPE = 'product_roadmap';

    public function __construct(private readonly Access $access, private readonly RoadmapShares $shares) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function module(): string
    {
        return 'product';
    }

    public function actions(): array
    {
        return ['view' => false];
    }

    public function find(string $id): ?Model
    {
        return RoadmapShare::query()->find($id);
    }

    public function canShare(User $user, Model $object): bool
    {
        return $object instanceof RoadmapShare && $this->access->may($user, 'product.view') && $this->access->may($user, 'product.roadmaps.share');
    }

    /** Whom a link was made for stands at the link itself; the policy for addresses outside reads it there. */
    public function recipients(array $linkIds): array
    {
        return [];
    }

    public function respond(SharedLink $link, Model $object, string $action, Request $request): Response
    {
        abort_unless($object instanceof RoadmapShare, 404);

        return Inertia::render('Product::Shared', $this->shares->page($object))->toResponse($request);
    }
}

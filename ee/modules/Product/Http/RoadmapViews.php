<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Authorization\Permissions;
use App\Models\User;
use App\SavedViews\ListSource;
use Illuminate\Validation\Rule;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\Roadmap;

/** The roadmap under a name, own or shared (S-1934). */
final class RoadmapViews extends ListSource
{
    public function __construct(private readonly Permissions $permissions) {}

    public function list(): string
    {
        return 'roadmap';
    }

    public function module(): string
    {
        return 'product';
    }

    public function scope(): string
    {
        return 'product:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && $this->permissions->allows($user, 'product.view');
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, [
            'product' => ['ulid'], 'goal' => ['ulid'], 'person' => ['ulid'], 'state' => [Rule::in(Initiative::STATES)],
            'view' => [Rule::in(Roadmap::VIEWS)], 'zoom' => [Rule::in(Roadmap::ZOOMS)], 'lanes' => [Rule::in(Roadmap::LANES)],
        ]);
        // What is gone meanwhile, or belongs to another company, is no filter.
        foreach (['product' => Product::query(), 'goal' => Goal::query(), 'person' => User::query()] as $name => $query) {
            if (isset($kept[$name]) && $query->whereKey($kept[$name])->doesntExist()) {
                unset($kept[$name]);
            }
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('product.roadmap', $address, false);
    }

    /** Not on the dashboard: a roadmap is looked at, not counted. */
    public function count(array $address, User $user): null
    {
        return null;
    }
}

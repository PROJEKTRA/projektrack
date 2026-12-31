<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * Who sees and changes a product. Every product is open to all who may see products until S-2060 narrows it here.
 * Of its projects a person reads only those they may open.
 */
final class Access
{
    /** @var array<string, list<string>|null> by user; null is every project */
    private array $seen = [];

    public function __construct(private readonly Permissions $permissions, private readonly ProjectDirectory $directory) {}

    public function product(string $id, User $user, string $permission = 'product.view'): Product
    {
        $product = Product::query()->find($id);
        abort_if($product === null, 404);
        abort_unless($this->may($user, 'product.view') && $this->may($user, $permission), 403);

        return $product;
    }

    /** A product whose plan the person may change; a closed one is only read. */
    public function changeable(string $id, User $user, string $permission = 'product.manage'): Product
    {
        $product = $this->product($id, $user, $permission);
        if ($product->state === 'closed') {
            throw ValidationException::withMessages(['product' => __('product:errors.closed')]);
        }

        return $product;
    }

    public function may(User $user, string $permission): bool
    {
        return $this->permissions->allows($user, $permission);
    }

    /** An app does what its token names; a person has no scopes. */
    public static function appMay(User $user, string $scope): bool
    {
        return ! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan($scope);
    }

    /** Whether the person, and the app they use, may change what people outside read. */
    public function mayShare(User $user): bool
    {
        return $this->may($user, 'product.roadmaps.share') && self::appMay($user, 'product:share');
    }

    /** What stands outside is changed only by who may share: for people and apps alike. */
    public function keepOutside(User $user): void
    {
        if (! $this->mayShare($user)) {
            throw ValidationException::withMessages(['product' => __('product:errors.outside')]);
        }
    }

    /** The day it is in the company. */
    public static function today(): string
    {
        return now(app(TenantContext::class)->current()->timezone)->toDateString();
    }

    /** A right in one project at least; which task it is asked again at the task. */
    public function mayAnywhere(User $user, string $permission): bool
    {
        return in_array($permission, $this->permissions->anywhere($user), true);
    }

    /** @return array{id: string, key: string, name: string, state: string, color: string, measure: string} a product as its pages head it */
    public function heading(Product $product): array
    {
        return ['id' => $product->id, 'key' => $product->key, 'name' => $product->name, 'state' => $product->state, 'color' => $product->color, 'measure' => $product->measure];
    }

    /** @return list<string>|null projects whose name the person may know; null for every one */
    public function projectIds(User $user): ?array
    {
        $key = "{$user->tenant_id}|{$user->id}";
        if (! array_key_exists($key, $this->seen)) {
            $open = fn (?string $project): bool => $this->permissions->allows($user, 'projects.view', $project) || $this->permissions->allows($user, 'work.view', $project);
            $this->seen[$key] = $open(null) ? null : array_values(array_filter($this->permissions->projectIds($user), $open));
        }

        return $this->seen[$key];
    }

    /**
     * Those of the projects the person may know, by name.
     *
     * @param  iterable<mixed>  $ids
     * @return list<array{id: string, name: string}>
     */
    public function projects(iterable $ids, User $user): array
    {
        $seen = $this->projectIds($user);
        $ids = Lists::strings($ids);
        $found = array_values($this->directory->projects($seen === null ? $ids : array_values(array_intersect($ids, $seen))));
        usort($found, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $found);
    }

    /** @return list<array{id: string, name: string}> active projects the person can put to a product */
    public function choices(User $user): array
    {
        $seen = $this->projectIds($user);
        $found = array_values(array_filter($this->directory->active(), fn (array $p): bool => $seen === null || in_array($p['id'], $seen, true)));

        return array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $found);
    }

    /** @return list<array{id: string, name: string}> people who can be responsible for something */
    public function people(): array
    {
        return array_values(User::query()->whereNull('deactivated_at')->where('user_type', '!=', 'portal')->orderBy('name')->orderBy('id')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all());
    }

    /** Somebody new must be active; who was named before and has left meanwhile may stay until somebody else is. */
    public function mustBeActive(?string $id, ?string $before): void
    {
        if ($id !== null && $id !== $before && ! in_array($id, array_column($this->people(), 'id'), true)) {
            throw ValidationException::withMessages(['responsible_id' => __('product:errors.person')]);
        }
    }

    /**
     * @param  iterable<mixed>  $ids
     * @return array<string, string> id => name; who has an account of a customer is not named: that takes the right to see customers
     */
    public function names(iterable $ids): array
    {
        $names = [];
        foreach (User::query()->whereIn('id', array_unique(Lists::strings($ids)))->get(['id', 'name', 'user_type']) as $user) {
            $names[$user->id] = $user->user_type === UserType::Portal ? __('product:idea.a_customer') : $user->name;
        }

        return $names;
    }
}

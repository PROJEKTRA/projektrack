<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Product\Domain\PortalIdeas;
use Modules\ServiceDesk\Contracts\PortalCustomers;

/** Ideas in the portal of customers (S-2071). What the visitor may not know of answers 404. */
class PortalIdeaController extends Controller
{
    public function __construct(private readonly PortalCustomers $portal, private readonly PortalIdeas $ideas, private readonly Permissions $permissions) {}

    public function index(Request $request): Response
    {
        $this->reads($request);
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $ours = $request->query('show') === 'ours';
        $page = max(1, $request->integer('page', 1));
        $found = $this->ideas->rows($ours, $page);

        return Inertia::render('Product::portal/Ideas', [
            'ideas' => $found['rows'], 'more' => $found['more'], 'page' => $page, 'show' => $ours ? 'ours' : 'all',
            'products' => self::named($this->ideas->products()), 'customers' => self::named(array_map(fn (array $c): string => $c['name'], $this->portal->customers())),
        ]);
    }

    public function show(Request $request, string $idea): Response
    {
        $this->reads($request);

        return Inertia::render('Product::portal/Idea', ['idea' => $this->ideas->one($idea)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->writes($request);
        $request->validate(['product_id' => ['required', 'string', 'ulid'], 'company_id' => ['nullable', 'string', 'ulid'], 'title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:10000']]);
        $made = $this->ideas->send($request->string('product_id')->toString(), $request->string('company_id')->toString() ?: null, $request->string('title')->trim()->toString(), $request->string('description')->trim()->toString() ?: null);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('product:portal.sent')]);

        return to_route('portal.ideas.show', $made->id);
    }

    public function vote(Request $request, string $idea): RedirectResponse
    {
        $this->writes($request);
        $this->ideas->vote($idea);

        return back();
    }

    public function unvote(Request $request, string $idea): RedirectResponse
    {
        $this->writes($request);
        $this->ideas->unvote($idea);

        return back();
    }

    /**
     * @param  array<string, string>  $names
     * @return list<array{id: string, name: string}>
     */
    private static function named(array $names): array
    {
        return array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
    }

    /** Who looks as a contact needs the right to see products, of the own roles. */
    private function reads(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($this->portal->visitor()->is($user) || in_array('product.view', $this->permissions->ofRoles($user), true)), 404);
    }

    /** Who looks as a contact never speaks for them. */
    private function writes(Request $request): void
    {
        abort_unless($this->portal->visitor()->is($request->user()), 403);
    }
}

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\AutomationPro\Domain\Connection;
use Modules\AutomationPro\Domain\Connections;

class ConnectionController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('AutomationPro::Connections', ['connections' => self::rows()]);
    }

    public function store(Request $request, Connections $connections): RedirectResponse
    {
        $made = $this->make($request, $connections);
        // Shown once, on the next page only.
        Inertia::flash('secret', ['id' => $made['connection']->id, 'text' => $made['secret'], 'key' => $made['key']]);

        return to_route('automation_pro.connections.index');
    }

    public function destroy(Request $request, string $connection, Connections $connections): RedirectResponse
    {
        $connections->delete(Connection::query()->findOrFail($connection), $this->currentUser($request));

        return to_route('automation_pro.connections.index');
    }

    #[ApiOperation(summary: 'Connections automation rules use', scope: 'automation_pro:read', permission: 'automation_pro.connections.manage', response: ['data' => [['id' => 'string', 'name' => 'string', 'direction' => 'string', 'url' => 'string|null', 'signed' => 'boolean', 'used_at' => 'string|null']]], tag: 'Automation')]
    public function list(): JsonResponse
    {
        return response()->json(['data' => self::rows()]);
    }

    #[ApiOperation(summary: 'Add a connection; the answer holds its secret, or the address to call, once. With signed, calls to us need the header X-Signature made with the key', scope: 'automation_pro:write', permission: 'automation_pro.connections.manage', response: ['id' => 'string', 'secret' => 'string', 'key' => 'string|null'], request: ['name' => 'string', 'direction' => 'string', 'url' => 'string|null', 'signed' => 'boolean'], status: 201, tag: 'Automation')]
    public function add(Request $request, Connections $connections): JsonResponse
    {
        $made = $this->make($request, $connections);

        return response()->json(['id' => $made['connection']->id, 'secret' => $made['secret'], 'key' => $made['key']], 201);
    }

    #[ApiOperation(summary: 'Delete a connection', scope: 'automation_pro:write', permission: 'automation_pro.connections.manage', response: ['deleted' => 'boolean'], tag: 'Automation')]
    public function remove(Request $request, string $connection, Connections $connections): JsonResponse
    {
        $connections->delete(Connection::query()->findOrFail($connection), $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    /** @return array{connection: Connection, secret: string, key: string|null} */
    private function make(Request $request, Connections $connections): array
    {
        $request->validate(['name' => ['required', 'string', 'max:120'], 'direction' => ['required', 'in:in,out'], 'url' => ['nullable', 'required_if:direction,out', 'string', 'max:500'], 'signed' => ['sometimes', 'boolean']]);
        $out = $request->string('direction')->toString() === 'out';

        return $connections->create($request->string('name')->trim()->toString(), $out ? 'out' : 'in', $out ? $request->string('url')->trim()->toString() : null, $this->currentUser($request), $request->boolean('signed'));
    }

    /** @return list<array{id: string, name: string, direction: string, url: string|null, signed: bool, used_at: string|null}> */
    private static function rows(): array
    {
        return array_values(Connection::query()->orderBy('name')->get()->map(fn (Connection $c): array => ['id' => $c->id, 'name' => $c->name, 'direction' => $c->direction, 'url' => $c->host(), 'signed' => $c->direction === 'in' && $c->secret !== null, 'used_at' => $c->used_at?->toIso8601String()])->all());
    }
}

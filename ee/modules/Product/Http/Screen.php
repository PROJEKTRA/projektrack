<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Http\Controllers\Controller;
use App\Support\Lists;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answers of the pages of a product. The endpoints of the API are the same methods with other answers
 * (AnswersApps), so that a page and an app can never do different things.
 */
abstract class Screen extends Controller
{
    /**
     * @param  array<string, mixed>  $data  what is read; an app gets this
     * @param  array<string, mixed>  $extra  what only the page needs, such as choices
     */
    protected function show(string $page, array $data, array $extra = []): Page|Response
    {
        return Inertia::render($page, [...$data, ...$extra]);
    }

    /**
     * @param  array<string, mixed>  $data  what an app gets
     * @param  string|null  $toast  identifier of a sentence for the page
     * @param  string|null  $to  address the page goes on to; null stays
     */
    protected function done(array $data = ['done' => true], ?string $toast = null, ?string $to = null, int $status = 200): Response
    {
        if ($toast !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __($toast)]);
        }

        return $to === null ? back() : redirect()->to($to);
    }

    /** A text of the request without spaces around it; null when it is empty. */
    protected static function text(Request $request, string $field): ?string
    {
        return $request->filled($field) ? $request->string($field)->trim()->toString() : null;
    }

    /** @return list<string> */
    protected static function list(Request $request, string $field): array
    {
        return Lists::strings($request->array($field));
    }
}

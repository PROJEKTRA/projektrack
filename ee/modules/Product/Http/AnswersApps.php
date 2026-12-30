<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use Symfony\Component\HttpFoundation\Response;

/** The same actions for an app: data instead of a page. */
trait AnswersApps
{
    protected function show(string $page, array $data, array $extra = []): Response
    {
        return response()->json($data);
    }

    protected function done(array $data = ['done' => true], ?string $toast = null, ?string $to = null, int $status = 200): Response
    {
        return response()->json($data, $status);
    }
}

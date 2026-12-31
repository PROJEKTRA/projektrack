<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\Burn;
use Modules\Product\Domain\ReleasePlan;

/** Burnup and burndown of a release (S-1943); the page of the release asks for the same. */
class BurnController extends Screen
{
    #[ApiOperation(summary: 'Work in all and work done of a release for each day, in the measure of the product, from its start until today or until the day it went out. "end" is an estimate from the pace of the last four weeks; "why" says why there is none: early (less than two weeks of finished work), still (nothing was finished lately), bare (what is open has no estimate), done, out, or big (too many tasks: there are no days either).', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['unit', 'days', 'end', 'why'], 'properties' => [
        'unit' => self::TEXT, 'days' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['day' => self::TEXT, 'all' => self::TEXT, 'done' => self::TEXT]]], 'end' => self::DAY, 'why' => self::NULLABLE,
    ]], tag: 'product')]
    public function days(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, Burn $burn): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);

        return response()->json($burn->read($model, $plan->find($model, $release), $user));
    }
}

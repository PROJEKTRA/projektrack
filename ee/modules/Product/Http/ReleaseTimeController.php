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
use Modules\Product\Domain\ReleasePlan;
use Modules\Product\Domain\ReleaseTime;
use Symfony\Component\HttpFoundation\Response;

/** The work of a release beside the time of the team (S-1942). The page of the release asks for it by itself. */
class ReleaseTimeController extends Screen
{
    private const array SHARES = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'percent'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'percent' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100]]]];

    private const array COUNT = ['type' => ['integer', 'null']];

    #[ApiOperation(summary: 'What is still open in a release beside the time the team has from today, or from its start, until the planned day. With "way" hours: "time" is what the people in the projects of the product have in minutes, less public holidays and absences, and "over" is how much work there is too much (below 0: time left). With "way" sprints: "average" is what a sprint of the last three reached, "needed" how many the open work takes, "left" how many fit in until then. "missing" counts open tasks without an estimate, which are in no figure; "fits" is null when nobody can say. "why" says why nothing is compared: closed, no_day, past, few (fewer than two people behind it besides the reader), sizes or no_sprints. "absences" is false when the company does not keep them. "shares" is only there for who may manage products.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['way', 'why', 'open', 'missing', 'fits'], 'properties' => [
        'way' => self::NULLABLE, 'why' => self::NULLABLE, 'from' => self::DAY, 'to' => self::DAY, 'unit' => self::TEXT, 'open' => self::TEXT, 'open_count' => self::NUMBER, 'missing' => self::NUMBER, 'time' => self::COUNT, 'over' => self::COUNT, 'people' => self::NUMBER, 'absences' => self::FLAG,
        'average' => self::NULLABLE, 'needed' => self::COUNT, 'left' => self::COUNT, 'fits' => ['type' => ['boolean', 'null']], 'shares' => self::SHARES,
    ]], tag: 'product')]
    public function time(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ReleaseTime $time): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $plan->find($model, $release);

        return response()->json([...$time->read($model, $one, $user), ...$model->measure === 'minutes' && $access->may($user, 'product.manage') ? ['shares' => $time->shares($model, $one, $user)] : []]);
    }

    #[ApiOperation(summary: 'Say how much of their time people have for a release, in whole percent. Who is not named stays as it is; at first everybody has 100.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['shares'], 'properties' => ['shares' => self::SHARES]], tag: 'product')]
    public function share(Request $request, string $product, string $release, Access $access, ReleaseTime $time): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['shares' => ['required', 'list', 'max:500'], 'shares.*' => ['array'], 'shares.*.id' => ['required', 'string', 'ulid', 'distinct'], 'shares.*.percent' => ['required', 'integer', 'between:0,100']], attributes: ['shares.*.percent' => __('product:time.share')]);
        $shares = [];
        foreach ($request->array('shares') as $row) {
            if (is_array($row) && is_string($row['id']) && is_numeric($row['percent'])) {
                $shares[$row['id']] = (int) $row['percent'];
            }
        }
        $time->set($model, $release, $shares, $user);

        return $this->done(toast: 'product:toast.saved');
    }
}

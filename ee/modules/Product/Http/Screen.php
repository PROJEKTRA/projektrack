<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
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
    protected const array TEXT = ['type' => 'string'];

    protected const array NULLABLE = ['type' => ['string', 'null']];

    protected const array DAY = ['type' => ['string', 'null'], 'format' => 'date'];

    protected const array NUMBER = ['type' => 'integer'];

    protected const array FLAG = ['type' => 'boolean'];

    protected const array IDS = ['type' => 'array', 'items' => ['type' => 'string']];

    protected const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    protected const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => self::FLAG]];

    protected const array NAMED = ['type' => ['object', 'null'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT]];

    protected const array PROGRESS = ['type' => 'object', 'description' => 'Work done and all work in the measure of the product ("unit": points, sizes as points, minutes or count), as decimal text or whole minutes. "first" and "last" are days of the tasks. "percent" is rounded down, and null where nothing can be counted. "missing" is how many of the "count" tasks have no estimate. Only projects the token user may open are counted, unless the company shows whole figures; then "beyond" says that others are in it.', 'properties' => [
        'unit' => ['type' => 'string'], 'all' => self::TEXT, 'done' => self::TEXT, 'percent' => ['type' => ['integer', 'null']], 'count' => self::NUMBER, 'done_count' => self::NUMBER, 'missing' => self::NUMBER, 'first' => self::DAY, 'last' => self::DAY, 'beyond' => self::FLAG,
    ]];

    protected const array TASK = ['type' => 'object', 'required' => ['id', 'key', 'title', 'project_id'], 'properties' => [
        'id' => self::TEXT, 'key' => self::TEXT, 'title' => self::TEXT, 'project_id' => self::TEXT, 'project' => self::TEXT, 'type' => self::TEXT, 'level' => [...self::NUMBER, 'description' => '1 is an epic, 0 a task.'], 'parent_id' => self::NULLABLE, 'release_id' => self::NULLABLE,
        'status_name' => self::TEXT, 'category' => ['type' => 'string', 'enum' => ['todo', 'in_progress', 'done']], 'assignee' => self::NULLABLE, 'points' => self::NULLABLE, 'size' => self::NULLABLE, 'minutes' => ['type' => ['integer', 'null']], 'due_date' => self::DAY,
    ]];

    protected const array HISTORY = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'at' => self::TEXT, 'by' => self::TEXT, 'field' => self::TEXT, 'old' => self::NULLABLE, 'new' => self::NULLABLE]]];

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

    /** What leaves the company needs a scope of its own with a token, besides the right of the person. */
    protected static function mayLeave(User $user, bool $leaves = true): void
    {
        abort_if($leaves && $user->currentAccessToken() instanceof ApiToken && ! $user->tokenCan('product:share'), 403);
    }

    /** @return list<string> */
    protected static function list(Request $request, string $field): array
    {
        return Lists::strings($request->array($field));
    }
}

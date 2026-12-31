<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\ReleaseNotes;
use Modules\Product\Domain\ReleasePlan;
use Symfony\Component\HttpFoundation\Response;

/** The notes of a release (S-2065). */
class NotesController extends Screen
{
    private const array TEXTS = ['type' => 'object', 'description' => 'Text by language, such as {"bs": "...", "de": "..."}.', 'additionalProperties' => self::TEXT];

    #[ApiOperation(summary: 'Published notes of a release, the last version first. Who may manage products also gets the draft and what is offered for it: titles of finished tasks that are in no notes yet, by groups.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['versions', 'languages'], 'properties' => [
        'versions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['version' => self::NUMBER, 'texts' => self::TEXTS, 'published_at' => self::TEXT]]], 'languages' => self::IDS,
        'draft' => ['type' => ['object', 'null'], 'properties' => ['texts' => self::TEXTS, 'tasks' => self::IDS, 'saved_at' => self::TEXT]], 'offer' => ['type' => ['object', 'null'], 'properties' => ['tasks' => self::IDS, 'count' => self::NUMBER, 'texts' => self::TEXTS]],
    ]], tag: 'product')]
    public function index(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ReleaseNotes $notes): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $plan->find($model, $release);
        $manage = $access->may($user, 'product.manage');

        return $this->show('Product::Notes', [
            'versions' => $notes->versions($one), 'languages' => $notes->languages(), 'draft' => $manage ? $notes->draft($one) : null, 'offer' => $manage ? $notes->offer($one, $user) : null,
        ], ['product' => $access->heading($model), 'release' => ['id' => $one->id, 'label' => $one->label(), 'state' => $one->state], 'may' => ['manage' => $manage, 'ai' => $manage && $notes->mayAsk($user)]]);
    }

    #[ApiOperation(summary: 'Save the draft of the notes. "tasks" are the ids of an offer that is in the text now; they are not offered again.', scope: 'product:write', permission: 'product.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['texts', 'saved_at'], 'properties' => ['texts' => self::TEXTS, 'saved_at' => [...self::NULLABLE, 'description' => 'saved_at of the draft the text was made from; null when there was none. Refused when somebody saved another one since.'], 'tasks' => self::IDS]], tag: 'product')]
    public function save(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ReleaseNotes $notes): Response
    {
        $user = $this->currentUser($request);
        $one = $plan->find($access->changeable($product, $user), $release);
        $request->validate(['texts' => ['present', 'array:'.implode(',', $notes->languages())], 'texts.*' => ['nullable', 'string', 'max:20000'], 'saved_at' => ['present', 'nullable', 'string', 'max:40'], 'tasks' => ['sometimes', 'list', 'max:1000'], 'tasks.*' => ['string', 'ulid']]);
        $texts = [];
        foreach ($request->array('texts') as $locale => $text) {
            if (is_string($locale) && is_string($text) && trim($text) !== '') {
                $texts[$locale] = trim($text);
            }
        }
        $notes->save($one, $texts, self::list($request, 'tasks'), self::text($request, 'saved_at'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Publish the draft as the next version. It is kept as it is; a correction is a new version. Without "partly" it is refused while the text of a language of the company is missing.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['version'], 'properties' => ['version' => self::NUMBER]], status: 201, request: ['type' => 'object', 'properties' => ['partly' => self::FLAG]], tag: 'product')]
    public function publish(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ReleaseNotes $notes): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['partly' => ['sometimes', 'boolean']]);
        $version = $notes->publish($model, $plan->find($model, $release), $request->boolean('partly'), $user);

        return $this->done(['version' => $version], 'product:toast.published', status: 201);
    }

    #[ApiOperation(summary: 'Ask AI to make sentences out of the lines of a draft. The answer is a proposal and is not saved. Only where the company has switched AI on; what is sent is logged.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['text'], 'properties' => ['text' => self::TEXT]], request: ['type' => 'object', 'required' => ['text', 'language'], 'properties' => ['text' => ['type' => 'string', 'maxLength' => 20000], 'language' => self::TEXT]], tag: 'product')]
    public function propose(Request $request, string $product, string $release, Access $access, ReleasePlan $plan, ReleaseNotes $notes): JsonResponse
    {
        $user = $this->currentUser($request);
        $plan->find($access->changeable($product, $user), $release);
        abort_unless($notes->mayAsk($user), 404);
        $request->validate(['text' => ['required', 'string', 'max:20000'], 'language' => ['required', Rule::in($notes->languages())]]);

        return response()->json(['text' => $notes->propose($request->string('text')->toString(), $request->string('language')->toString(), $user)]);
    }
}

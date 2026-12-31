<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\I18n\Locales;
use App\I18n\TenantLanguages;
use App\Licensing\EditionGate;
use App\Modules\ModuleRegistry;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\RoadmapShare;
use Modules\Product\Domain\RoadmapShares;
use Symfony\Component\HttpFoundation\Response;

/** Links to a roadmap for people outside (S-1937). */
class RoadmapShareController extends Screen
{
    private const array CHOICE = [
        'product_id' => [...self::NULLABLE, 'description' => 'One product; without it every active one.'], 'locale' => [...self::NULLABLE, 'description' => 'Language of the page; the one of the company without it.'],
        'dates' => ['type' => 'string', 'enum' => RoadmapShare::DATES, 'default' => 'none'], 'products' => [...self::FLAG, 'default' => false], 'goals' => [...self::FLAG, 'default' => false], 'states' => [...self::FLAG, 'default' => false],
    ];

    private const array SHOWN = ['type' => 'object', 'required' => ['title', 'seller', 'columns'], 'properties' => [
        'title' => self::TEXT, 'seller' => self::TEXT, 'locale' => self::TEXT, 'dir' => self::TEXT, 'nothing' => self::TEXT,
        'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => self::TEXT, 'label' => self::TEXT, 'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['title'], 'properties' => ['title' => self::TEXT, 'product' => self::TEXT, 'goal' => self::TEXT, 'state' => self::TEXT, 'when' => self::TEXT]]]]]],
    ]];

    #[ApiOperation(summary: 'Links to roadmaps with their end and last visit, and the initiatives with their mark "may be shown outside". ?product narrows both down.', scope: 'product:read', permission: 'product.roadmaps.share', response: ['type' => 'object', 'required' => ['links', 'entries'], 'properties' => [
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'product' => self::NULLABLE, 'for' => self::NULLABLE, 'by' => self::TEXT, 'dates' => self::TEXT, 'products' => self::FLAG, 'goals' => self::FLAG, 'states' => self::FLAG, 'until' => self::TEXT, 'ended' => self::FLAG, 'visited' => self::NULLABLE]]],
        'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'product_id' => self::TEXT, 'title' => self::TEXT, 'horizon' => self::TEXT, 'outside' => self::FLAG]]],
    ]], tag: 'product')]
    public function index(Request $request, Access $access, RoadmapShares $shares, TenantLanguages $languages, ExternalSharing $sharing, SharedLinks $links): Page|Response
    {
        $user = $this->currentUser($request);
        abort_unless($access->may($user, 'product.view'), 403);
        $request->validate(['product' => ['nullable', 'string', 'ulid']]);
        $product = $request->filled('product') ? $access->product($request->string('product')->toString(), $user) : null;

        return $this->show('Product::RoadmapShares', ['links' => $shares->links($product?->id), 'entries' => $shares->entries($product?->id)], [
            'product' => $product === null ? null : $access->heading($product), 'products' => array_values(Product::query()->where('state', 'active')->orderBy('name')->orderBy('id')->get()->map(fn (Product $p): array => ['id' => $p->id, 'name' => $p->name])->all()),
            'languages' => $languages->options($languages->forOrganization()), 'language' => self::own($languages),
            'limits' => ['domains' => $sharing->domains(), 'days' => $links->maxDays(), 'usual' => min($links->maxDays(), SharedLinks::DEFAULT_DAYS), 'password' => SharedLinks::PASSWORD_MIN],
        ]);
    }

    #[ApiOperation(summary: 'The page somebody outside would see with these choices, before a link is made.', scope: 'product:read', permission: 'product.roadmaps.share', response: self::SHOWN, request: ['type' => 'object', 'properties' => self::CHOICE], tag: 'product')]
    public function preview(Request $request, Access $access, RoadmapShares $shares, TenantLanguages $languages): JsonResponse
    {
        return response()->json($shares->page(new RoadmapShare($this->choice($request, $access, $languages))));
    }

    #[ApiOperation(summary: 'Make a link to a roadmap. It shows titles of marked initiatives in now, next and later; everything else is off until it is chosen. The address is answered once. Needs the scope product:share.', scope: 'product:share', permission: 'product.roadmaps.share', response: ['type' => 'object', 'required' => ['id', 'url', 'until'], 'properties' => ['id' => self::TEXT, 'url' => self::TEXT, 'until' => self::TEXT]], status: 201, request: ['type' => 'object', 'properties' => [...self::CHOICE, 'recipient' => [...self::NULLABLE, 'description' => 'The address it is for; needed where the company allows some domains only.'], 'days' => self::NUMBER, 'password' => self::NULLABLE]], tag: 'product')]
    public function store(Request $request, Access $access, RoadmapShares $shares, TenantLanguages $languages, ExternalSharing $sharing, SharedLinks $links): JsonResponse
    {
        $user = $this->currentUser($request);
        $choice = $this->choice($request, $access, $languages);
        if ($choice['product_id'] !== null) {
            $access->changeable($choice['product_id'], $user, 'product.roadmaps.share');
        }
        $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:'.$links->maxDays()], 'password' => ['nullable', 'string', 'min:'.SharedLinks::PASSWORD_MIN, 'max:'.SharedLinks::PASSWORD_MAX]]);
        $recipient = $sharing->recipientOfCopy($request, 'roadmap', $user);

        return response()->json($shares->create($choice, $recipient, $request->filled('days') ? $request->integer('days') : SharedLinks::DEFAULT_DAYS, $request->filled('password') ? $request->string('password')->toString() : null, $user), 201);
    }

    #[ApiOperation(summary: 'Withdraw a link to a roadmap. It ends at once.', scope: 'product:share', permission: 'product.roadmaps.share', response: self::DONE, tag: 'product')]
    public function destroy(Request $request, string $share, RoadmapShares $shares): Response
    {
        $shares->withdraw(RoadmapShare::query()->findOrFail($share), $this->currentUser($request));

        return $this->done(toast: 'product:toast.withdrawn');
    }

    #[ApiOperation(summary: 'Say that an initiative may be shown outside, or take that back. Links that are out follow at once.', scope: 'product:share', permission: 'product.roadmaps.share', response: self::DONE, request: ['type' => 'object', 'required' => ['outside'], 'properties' => ['outside' => self::FLAG]], tag: 'product')]
    public function mark(Request $request, string $product, string $initiative, Access $access, RoadmapShares $shares, EditionGate $editions, ModuleRegistry $modules): Response
    {
        $user = $this->currentUser($request);
        $request->validate(['outside' => ['required', 'boolean']]);
        // Taking back works always: without a license and for a closed product too.
        $model = $request->boolean('outside') ? $access->changeable($product, $user, 'product.roadmaps.share') : $access->product($product, $user, 'product.roadmaps.share');
        abort_if($request->boolean('outside') && ! $editions->allows($modules->get('product')->edition), 403);
        $shares->mark(Initiative::query()->where('product_id', $model->id)->findOrFail($initiative), $request->boolean('outside'), $user);

        return $this->done();
    }

    /** @return array{product_id: string|null, locale: string, dates: string, products: bool, goals: bool, states: bool} */
    private function choice(Request $request, Access $access, TenantLanguages $languages): array
    {
        $request->validate(['product_id' => ['nullable', 'string', 'ulid'], 'locale' => ['nullable', Rule::in($languages->forOrganization())], 'dates' => ['nullable', Rule::in(RoadmapShare::DATES)], 'products' => ['sometimes', 'boolean'], 'goals' => ['sometimes', 'boolean'], 'states' => ['sometimes', 'boolean']]);
        $product = self::text($request, 'product_id');

        return [
            'product_id' => $product === null ? null : $access->product($product, $this->currentUser($request))->id, 'locale' => self::text($request, 'locale') ?? self::own($languages),
            'dates' => self::text($request, 'dates') ?? 'none', 'products' => $request->boolean('products'), 'goals' => $request->boolean('goals'), 'states' => $request->boolean('states'),
        ];
    }

    private static function own(TenantLanguages $languages): string
    {
        return $languages->official(Locales::normalize(app(TenantContext::class)->current()->default_locale));
    }
}

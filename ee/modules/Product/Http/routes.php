<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Product\Http\BacklogApiController;
use Modules\Product\Http\BacklogController;
use Modules\Product\Http\BurnApiController;
use Modules\Product\Http\BurnController;
use Modules\Product\Http\GoalApiController;
use Modules\Product\Http\GoalController;
use Modules\Product\Http\IdeaApiController;
use Modules\Product\Http\IdeaController;
use Modules\Product\Http\IdeaOutsideApiController;
use Modules\Product\Http\IdeaOutsideController;
use Modules\Product\Http\InitiativeApiController;
use Modules\Product\Http\InitiativeController;
use Modules\Product\Http\NotesApiController;
use Modules\Product\Http\NotesController;
use Modules\Product\Http\PortalIdeaController;
use Modules\Product\Http\ProductApiController;
use Modules\Product\Http\ProductController;
use Modules\Product\Http\ReleaseApiController;
use Modules\Product\Http\ReleaseController;
use Modules\Product\Http\ReleaseTimeApiController;
use Modules\Product\Http\ReleaseTimeController;
use Modules\Product\Http\RoadmapApiController;
use Modules\Product\Http\RoadmapController;
use Modules\Product\Http\RoadmapShareApiController;
use Modules\Product\Http\RoadmapShareController;

/*
 * E19: the pages and the endpoints of a product. Each action is one method for both, so each stands here once. What a
 * person may not know of answers 404, asked in the controllers (Access); the right for the company stands at the route.
 *
 * Verb, address, method, name, right; then what is special: "scope" of the API other than read and write, "ending" for
 * what must work without a license too, "also" and "api" for more middleware on both or on the API.
 */
$manage = 'product.manage';
$view = 'product.view';

$products = [
    ['get', '/', 'index', 'index', $view],
    ['post', '/', 'store', 'store', $manage],
    ['get', '{product}', 'overview', 'show', $view],
    ['put', '{product}', 'update', 'update', $manage],
    ['put', '{product}/projects', 'projects', 'projects', $manage],
    ['put', '{product}/closed', 'close', 'close', $manage],
    ['get', '{product}/tasks', 'find', 'find', $view],
];

$releases = [
    ['get', '{product}/releases', 'index', 'releases.index', $view],
    ['post', '{product}/releases', 'store', 'releases.store', $manage],
    ['get', '{product}/releases/{release}', 'release', 'releases.show', $view],
    ['put', '{product}/releases/{release}', 'update', 'releases.update', $manage],
    // The right for each task is asked at the task.
    ['put', '{product}/releases/{release}/tasks', 'tasks', 'releases.tasks', $view],
    ['put', '{product}/releases/{release}/released', 'out', 'releases.out', $manage],
    ['delete', '{product}/releases/{release}/released', 'takeBack', 'releases.back', $manage],
    ['put', '{product}/releases/{release}/dropped', 'drop', 'releases.drop', $manage],
    ['delete', '{product}/releases/{release}/dropped', 'takeUp', 'releases.take_up', $manage],
];

$initiatives = [
    ['get', '{product}/initiatives', 'index', 'initiatives.index', $view],
    ['post', '{product}/initiatives', 'store', 'initiatives.store', $manage],
    ['get', '{product}/initiatives/{initiative}', 'initiative', 'initiatives.show', $view],
    ['put', '{product}/initiatives/{initiative}', 'update', 'initiatives.update', $manage],
    ['put', '{product}/initiatives/{initiative}/place', 'place', 'initiatives.place', $manage],
    ['put', '{product}/initiatives/{initiative}/items', 'items', 'initiatives.items', $manage],
    ['delete', '{product}/initiatives/{initiative}', 'destroy', 'initiatives.destroy', $manage],
    ['delete', '{product}/initiatives/{initiative}/deleted', 'restore', 'initiatives.restore', $manage],
];

$notes = [
    ['get', '{product}/releases/{release}/notes', 'index', 'notes.index', $view],
    ['put', '{product}/releases/{release}/notes', 'save', 'notes.save', $manage],
    ['post', '{product}/releases/{release}/notes/published', 'publish', 'notes.publish', $manage],
    ['post', '{product}/releases/{release}/notes/proposal', 'propose', 'notes.propose', $manage, ['api' => ['scope:ai:write']]],
];

$burn = [
    ['get', '{product}/releases/{release}/progress', 'days', 'releases.progress', $view],
];

$time = [
    ['get', '{product}/releases/{release}/time', 'time', 'releases.time', $view],
    ['put', '{product}/releases/{release}/time', 'share', 'releases.share', $manage],
];

$backlog = [
    ['get', '{product}/backlog', 'index', 'backlog.index', $view],
    ['put', '{product}/backlog/{issue}/place', 'move', 'backlog.move', $manage],
    ['put', '{product}/backlog/{issue}/refinement', 'refine', 'backlog.refine', $manage],
    // Also needs the right to order the tasks of the project.
    ['get', '{product}/backlog/order', 'order', 'backlog.order', $view],
    ['put', '{product}/backlog/order', 'take', 'backlog.take', $view],
    ['delete', '{product}/backlog/order', 'giveBack', 'backlog.back', $view],
];

$share = 'product.roadmaps.share';
$shares = [
    ['get', 'roadmap/shares', 'index', 'shares.index', $share],
    ['post', 'roadmap/shares/preview', 'preview', 'shares.preview', $share, ['scope' => 'read']],
    ['post', 'roadmap/shares', 'store', 'shares.store', $share, ['scope' => 'share']],
    ['delete', 'roadmap/shares/{share}', 'destroy', 'shares.destroy', $share, ['scope' => 'share', 'ending' => true]],
    // Marking asks for the license itself.
    ['put', '{product}/initiatives/{initiative}/outside', 'mark', 'shares.mark', $share, ['scope' => 'share', 'ending' => true]],
];

$roadmap = [
    ['get', 'roadmap', 'index', 'roadmap', $view],
];

$goals = [
    ['get', '{product}/goals', 'index', 'goals.index', $view],
    ['post', '{product}/goals', 'store', 'goals.store', $manage],
    ['get', '{product}/goals/{goal}', 'goal', 'goals.show', $view],
    ['put', '{product}/goals/{goal}', 'update', 'goals.update', $manage],
    ['put', '{product}/goals/{goal}/closed', 'close', 'goals.close', $manage],
    ['delete', '{product}/goals/{goal}', 'destroy', 'goals.destroy', $manage],
];

$suggest = 'product.ideas.submit';
$decide = 'product.ideas.manage';
$ideas = [
    ['get', '{product}/ideas', 'index', 'ideas.index', $view],
    ['get', '{product}/ideas/similar', 'similar', 'ideas.similar', $view],
    ['get', '{product}/ideas/contacts', 'contacts', 'ideas.contacts', $suggest],
    ['post', '{product}/ideas', 'store', 'ideas.store', $suggest],
    ['get', '{product}/ideas/{idea}', 'idea', 'ideas.show', $view],
    ['put', '{product}/ideas/{idea}', 'update', 'ideas.update', $suggest],
    ['get', '{product}/ideas/{idea}/audience', 'audience', 'ideas.audience', $decide],
    ['put', '{product}/ideas/{idea}/state', 'decide', 'ideas.decide', $decide, ['also' => ['throttle:20,1']]],
    ['delete', '{product}/ideas/{idea}', 'destroy', 'ideas.destroy', $decide],
    ['post', '{product}/ideas/{idea}/vote', 'vote', 'ideas.vote', $suggest],
    ['delete', '{product}/ideas/{idea}/vote', 'unvote', 'ideas.unvote', $suggest],
    ['post', '{product}/ideas/{idea}/work', 'make', 'ideas.make', $decide],
    ['put', '{product}/ideas/{idea}/work', 'link', 'ideas.link', $decide],
    ['delete', '{product}/ideas/{idea}/work', 'unlink', 'ideas.unlink', $decide],
    ['post', '{product}/ideas/{idea}/customers', 'ask', 'ideas.ask', $suggest],
    ['delete', '{product}/ideas/{idea}/customers/{asked}', 'unask', 'ideas.unask', $suggest],
    ['post', '{product}/ideas/{idea}/files', 'attach', 'ideas.attach', $suggest],
    ['get', '{product}/ideas/{idea}/files/{file}', 'file', 'ideas.file', $view],
    ['delete', '{product}/ideas/{idea}/files/{file}', 'detach', 'ideas.detach', $suggest],
];

$outside = [
    ['put', '{product}/portal', 'portal', 'ideas.portal', $decide, ['scope' => 'share', 'ending' => true]],
    ['put', '{product}/ideas/{idea}/outside', 'mark', 'ideas.outside', $decide, ['scope' => 'share', 'ending' => true]],
];

$pages = [
    [IdeaOutsideController::class, IdeaOutsideApiController::class, $outside],
    [RoadmapShareController::class, RoadmapShareApiController::class, $shares],
    [RoadmapController::class, RoadmapApiController::class, $roadmap],
    [BacklogController::class, BacklogApiController::class, $backlog],
    [IdeaController::class, IdeaApiController::class, $ideas],
    [GoalController::class, GoalApiController::class, $goals],
    [ProductController::class, ProductApiController::class, $products],
    [BurnController::class, BurnApiController::class, $burn],
    [ReleaseTimeController::class, ReleaseTimeApiController::class, $time],
    [NotesController::class, NotesApiController::class, $notes],
    [ReleaseController::class, ReleaseApiController::class, $releases],
    [InitiativeController::class, InitiativeApiController::class, $initiatives],
];
$ids = ['product', 'release', 'initiative', 'goal', 'issue', 'idea', 'asked', 'file', 'share'];

Route::middleware(['web', 'auth', 'verified'])->prefix('products')->name('product.')->group(function () use ($pages, $ids) {
    foreach ($pages as [$controller, , $routes]) {
        foreach ($routes as $route) {
            [$verb, $path, $method, $name, $right] = $route;
            $special = $route[5] ?? [];
            Route::match([$verb], $path, [$controller, $method])->whereUlid($ids)
                ->middleware([isset($special['ending']) ? 'module:product,ending' : 'module:product', "permission:{$right}", ...$special['also'] ?? []])->name($name);
        }
    }
});

// In the portal of customers (S-2071): accounts of the portal reach no endpoint, so these pages have none.
Route::middleware(['web', 'auth', 'module:servicedesk', 'module:product', 'portal.staff', 'access:portal'])->prefix('portal/ideas')->name('portal.ideas.')->controller(PortalIdeaController::class)->whereUlid(['idea'])->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
    Route::get('{idea}', 'show')->name('show');
    Route::post('{idea}/vote', 'vote')->middleware('throttle:60,1')->name('vote');
    Route::delete('{idea}/vote', 'unvote')->middleware('throttle:60,1')->name('unvote');
});

Route::prefix('api/v1/products')->name('api.v1.product.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api'])
    ->group(function () use ($pages, $ids) {
        foreach ($pages as [, $controller, $routes]) {
            foreach ($routes as $route) {
                [$verb, $path, $method, $name, $right] = $route;
                $special = $route[5] ?? [];
                Route::match([$verb], $path, [$controller, $method])->whereUlid($ids)
                    ->middleware([isset($special['ending']) ? 'module:product,ending' : 'module:product', 'scope:product:'.($special['scope'] ?? ($verb === 'get' ? 'read' : 'write')), "permission:{$right}", ...$special['also'] ?? [], ...$special['api'] ?? []])->name($name);
            }
        }
    });

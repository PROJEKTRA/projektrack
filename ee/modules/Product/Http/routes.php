<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Product\Http\ProductApiController;
use Modules\Product\Http\ProductController;
use Modules\Product\Http\ReleaseApiController;
use Modules\Product\Http\ReleaseController;

/*
 * E19: the pages and the endpoints of a product. Each action is one method for both, so each stands here once. What a
 * person may not know of answers 404, asked in the controllers (Access); the right for the company stands at the route.
 *
 * Verb, address, method, name, right.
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
    ['put', '{product}/releases/{release}/dropped', 'drop', 'releases.drop', $manage],
    ['delete', '{product}/releases/{release}/dropped', 'takeUp', 'releases.take_up', $manage],
];

Route::middleware(['web', 'auth', 'verified', 'module:product'])->prefix('products')->name('product.')->group(function () use ($products, $releases) {
    foreach ([ProductController::class => $products, ReleaseController::class => $releases] as $controller => $routes) {
        foreach ($routes as [$verb, $path, $method, $name, $right]) {
            Route::match([$verb], $path, [$controller, $method])->whereUlid(['product', 'release'])->middleware("permission:{$right}")->name($name);
        }
    }
});

Route::prefix('api/v1/products')->name('api.v1.product.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:product'])
    ->group(function () use ($products, $releases) {
        foreach ([ProductApiController::class => $products, ReleaseApiController::class => $releases] as $controller => $routes) {
            foreach ($routes as [$verb, $path, $method, $name, $right]) {
                Route::match([$verb], $path, [$controller, $method])->whereUlid(['product', 'release'])
                    ->middleware(['scope:product:'.($verb === 'get' ? 'read' : 'write'), "permission:{$right}"])->name($name);
            }
        }
    });

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\QuoteDrafts\Http\DraftController;

Route::middleware(['web', 'auth', 'verified', 'module:quote_drafts', 'permission:quotes.create', 'throttle:20,1'])
    ->post('quotes/{quote}/proposal', [DraftController::class, 'draft'])->middleware(KeepFlash::class)->whereUlid('quote')->name('quote_drafts.draft');

Route::middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:quote_drafts', 'scope:quote_drafts:write', 'scope:quotes:read', 'permission:quotes.create'])
    ->post('api/v1/quotes/{quote}/proposal', [DraftController::class, 'propose'])->whereUlid('quote')->name('api.v1.quote_drafts.draft');

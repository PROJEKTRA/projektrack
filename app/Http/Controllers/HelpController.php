<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Branding\Brand;
use App\Help\HelpLibrary;
use Illuminate\Http\JsonResponse;

/** The guides in the language of the person, for the help beside every page (PRD-HELP-01). */
class HelpController extends Controller
{
    public function __invoke(HelpLibrary $help, Brand $brand): JsonResponse
    {
        return response()->json(['guides' => $help->guides(app()->getLocale(), $brand->name())]);
    }
}

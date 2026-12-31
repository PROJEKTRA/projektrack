<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Admin\LanguageController as LanguagePage;
use App\Http\Controllers\Admin\StringController as StringPage;
use App\Http\Controllers\Controller;
use App\I18n\StringEditor;
use App\I18n\TenantLanguages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Languages of the company and its own words by API (S-1870), with the checks of the pages.
 */
class LanguageController extends Controller
{
    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    private const array IDENTIFIER = ['type' => 'string', 'maxLength' => 160, 'description' => 'Such as core:common.save'];

    #[ApiOperation(summary: 'The languages: shipped ones, own ones, which are offered, and how much of each is there.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['locale', 'name', 'direction', 'kind', 'active', 'is_default', 'completeness', 'users'], 'properties' => ['locale' => ['type' => 'string'], 'name' => ['type' => 'string'], 'direction' => ['type' => 'string', 'enum' => ['ltr', 'rtl']], 'kind' => ['type' => 'string', 'enum' => ['shipped', 'preview', 'custom', 'pseudo']], 'based_on' => ['type' => ['string', 'null']], 'active' => ['type' => 'boolean'], 'is_default' => ['type' => 'boolean'], 'completeness' => ['type' => 'integer', 'description' => 'Percent.'], 'users' => ['type' => 'integer']]]]]])]
    public function index(TenantLanguages $languages): JsonResponse
    {
        return response()->json(['data' => $languages->describe()]);
    }

    #[ApiOperation(summary: 'Copy a language into an own one.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['locale'], 'properties' => ['locale' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['from', 'locale', 'name', 'direction'], 'properties' => ['from' => ['type' => 'string'], 'locale' => ['type' => 'string'], 'name' => ['type' => 'string', 'maxLength' => 60], 'direction' => ['type' => 'string', 'enum' => ['ltr', 'rtl']]]])]
    public function store(Request $request, TenantLanguages $languages): JsonResponse
    {
        return response()->json(['locale' => LanguagePage::copied($request, $languages, $this->currentUser($request))->locale], 201);
    }

    #[ApiOperation(summary: 'Offer a language to the people of the company, or no longer.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['active'], 'properties' => ['active' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['active'], 'properties' => ['active' => ['type' => 'boolean']]], invalid: true)]
    public function update(Request $request, TenantLanguages $languages, string $locale): JsonResponse
    {
        return response()->json(['active' => LanguagePage::offered($request, $languages, $locale, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'The words of a language as the file the import takes: "messages" are those of the language, "source" the originals.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['format', 'locale', 'messages', 'source'], 'properties' => ['format' => ['type' => 'string'], 'version' => ['type' => 'integer'], 'locale' => ['type' => 'string'], 'name' => ['type' => 'string'], 'direction' => ['type' => 'string'], 'based_on' => ['type' => ['string', 'null']], 'messages' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']], 'source' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]], invalid: true)]
    public function export(TenantLanguages $languages, string $locale): JsonResponse
    {
        return (new LanguagePage)->export($languages, $locale);
    }

    #[ApiOperation(summary: 'Take the words of a file (multipart/form-data, field "file", JSON) into an own language.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['imported'], 'properties' => ['imported' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/json']]], requestType: 'multipart/form-data')]
    public function import(Request $request, TenantLanguages $languages, string $locale): JsonResponse
    {
        return response()->json(['imported' => LanguagePage::imported($request, $languages, $locale, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'The strings of a language, page by page. Query: q, component, filter (all, customized, untranslated, source_changed), page.', scope: 'core:admin', permission: 'core.strings.customize', response: ['type' => 'object', 'required' => ['rows', 'total', 'page', 'pages'], 'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['identifier', 'source', 'original', 'override'], 'properties' => ['identifier' => self::IDENTIFIER, 'component' => ['type' => 'string'], 'source' => ['type' => 'string'], 'original' => ['type' => ['string', 'null']], 'override' => ['type' => ['string', 'null'], 'description' => 'The own text.'], 'needs_review' => ['type' => 'boolean'], 'source_changed' => ['type' => 'boolean'], 'protected' => ['type' => 'boolean', 'description' => 'A legal notice: needs a right of its own.']]]], 'total' => ['type' => 'integer'], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'components' => ['type' => 'array', 'items' => ['type' => 'string']]]], invalid: true)]
    public function strings(Request $request, StringEditor $editor, string $locale): JsonResponse
    {
        return response()->json(StringPage::found($request, $editor, $locale)[1]);
    }

    #[ApiOperation(summary: 'Use an own text for one string.', scope: 'core:admin', permission: 'core.strings.customize', response: self::DONE, request: ['type' => 'object', 'required' => ['identifier', 'value'], 'properties' => ['identifier' => self::IDENTIFIER, 'value' => ['type' => 'string']]])]
    public function keep(Request $request, StringEditor $editor, string $locale): JsonResponse
    {
        StringPage::kept($request, $editor, $locale, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take the own text of a string away: the shipped one applies again.', scope: 'core:admin', permission: 'core.strings.customize', response: self::DONE, request: ['type' => 'object', 'required' => ['identifier'], 'properties' => ['identifier' => self::IDENTIFIER]])]
    public function reset(Request $request, StringEditor $editor, string $locale): JsonResponse
    {
        StringPage::shipped($request, $editor, $locale, $this->currentUser($request));

        return response()->json(['done' => true]);
    }
}

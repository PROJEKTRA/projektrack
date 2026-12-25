<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\I18n\Countries;
use App\I18n\TenantLanguages;
use App\Tenancy\SignUps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;

/** The form a company opens its workspace with (S-1776), at the domain of the sign-up only. */
class SignUpController extends Controller
{
    public function create(Request $request, TenantLanguages $languages): Response
    {
        return Inertia::render('auth/SignUp', [
            'sent' => $request->session()->get('signed_up') === true,
            'languages' => $languages->options($languages->forOrganization()),
            'texts' => (object) SignUps::texts(),
            'people' => config()->integer('projektrack.sign_up.people', 3),
        ]);
    }

    public function store(Request $request, SignUps $signUps, TenantLanguages $languages): RedirectResponse
    {
        $request->merge(['email' => Str::lower(trim($request->string('email')->toString()))]);
        /** @var array{company: string, name: string, email: string, country: string, locale: string} $data */
        $data = $request->validate([
            'company' => ['required', 'string', 'max:200'],
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'max:254', 'email:rfc'],
            'country' => ['required', 'string', Rule::in(Countries::CODES)],
            'locale' => ['required', 'string', Rule::in($languages->forOrganization())],
            ...(SignUps::texts() === [] ? [] : ['accepted' => ['accepted']]),
        ]);
        // A person does not see this field; a program fills it in and gets the usual answer.
        if ($request->string('website')->toString() === '') {
            $signUps->request(['company' => $data['company'], 'name' => $data['name'], 'email' => $data['email'], 'country' => $data['country'], 'locale' => $data['locale']]);
        }

        return to_route('signup', ['language' => $data['locale']])->with('signed_up', true);
    }

    /** Opening the link changes nothing: programs that read mail open links too. */
    public function show(SignUps $signUps, string $signUp, string $token): Response
    {
        $found = $signUps->find($signUp, $token);

        return Inertia::render('auth/SignUpConfirm', ['valid' => $found !== null, 'company' => $found?->company]);
    }

    public function confirm(SignUps $signUps, string $signUp, string $token): Answer
    {
        $target = $signUps->confirm($signUp, $token);

        // To the address of the new workspace: another host, so the browser leaves this page.
        return $target === null ? to_route('signup.confirm', [$signUp, $token]) : Inertia::location($target);
    }
}

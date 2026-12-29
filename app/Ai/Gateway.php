<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Ai;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The only way to AI (ADR-0009). Callers load the data as the person who
 * asks, so nobody learns through AI what they may not see, and keep a way
 * that works without.
 */
interface Gateway
{
    /** Whether this person gets the help offered. */
    public function available(User $user, string $useCase): bool;

    /** Name of the provider this use goes to, for a person to see before it is sent; null when it is not set up. */
    public function provider(string $useCase): ?string;

    /** Whether the administrator lets this kind of data go there for this use. */
    public function sends(string $useCase, string $category): bool;

    /**
     * @param  array<string, string>  $data  text by category; a category the administrator did not allow is left out
     * @param  string  $task  what the person wants, besides the instructions of the use case
     * @param  string|null  $locale  language of the answer; that of the person by default
     * @param  list<string>  $hide  names to replace before anything is sent, besides those of the users
     * @param  string|null  $rule  the automation rule that asks
     * @param  string|null  $picture  a JPEG that goes along, only where the category "pictures" is allowed; nothing on it is hidden
     *
     * @throws ValidationException in the language set now, with the key "ai"
     */
    public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null, ?string $picture = null): Answer;

    /** A person took the proposal, or did not. */
    public function decided(string $request, bool $accepted, ?string $userId): void;
}

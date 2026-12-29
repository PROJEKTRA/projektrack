<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Ai;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Without the AI module there is no AI. */
final class NoGateway implements Gateway
{
    public function available(User $user, string $useCase): bool
    {
        return false;
    }

    public function provider(string $useCase): ?string
    {
        return null;
    }

    public function sends(string $useCase, string $category): bool
    {
        return false;
    }

    public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null, ?string $picture = null): Answer
    {
        throw ValidationException::withMessages(['ai' => __('core:ai.off')]);
    }

    public function decided(string $request, bool $accepted, ?string $userId): void {}
}

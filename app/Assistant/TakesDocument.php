<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** An action that can keep the document as the proof of what it enters, such as the receipt of an expense (S-1864). */
interface TakesDocument extends Action
{
    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public function runWith(User $user, array $values, UploadedFile $document): Done;
}

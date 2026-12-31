<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Modules;

/** What somebody has to know before a module is switched off (S-1998), beside that its pages disappear. Tagged with self::TAG. */
interface LeavingNote
{
    public const string TAG = 'modules.leaving';

    /** Key of the module. */
    public function module(): string;

    /** In the language of the reader; null when nothing is concerned. */
    public function text(): ?string;
}

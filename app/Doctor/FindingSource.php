<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Doctor;

/**
 * A module's own findings for the doctor (BL-031), registered with the tag
 * below. Titles and fixes are core:doctor.<check> strings like all others.
 */
interface FindingSource
{
    public const string TAG = 'doctor.findings';

    /** @return list<Finding> */
    public function findings(): array;
}

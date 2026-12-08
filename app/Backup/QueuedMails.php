<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Backup;

/**
 * A module that queues mails in its own table (BL-036). The jobs are not in a
 * backup, so after a restore the module marks its queued mails as failed,
 * records that per tenant and says how many. Tagged with self::TAG.
 */
interface QueuedMails
{
    public const string TAG = 'backup.queued_mails';

    /** Runs inside the restore transaction; returns the number of mails marked as failed. */
    public function failAfterRestore(): int;
}

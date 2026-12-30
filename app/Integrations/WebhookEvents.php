<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

/**
 * For a module that says itself what its webhooks tell, with Webhooks::tell(). What its rules start on is then not
 * sent: rules stay inside and may hear of more than another system. Bound with the tag.
 */
interface WebhookEvents
{
    public const string TAG = 'core.webhook-events';

    /** The key of the module; its events begin with it. */
    public function module(): string;

    /** @return array<string, string> the id of the words for each event */
    public function events(): array;
}

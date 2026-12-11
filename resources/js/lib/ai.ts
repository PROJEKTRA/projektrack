/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import DecisionController from '@/actions/Modules/Ai/Http/DecisionController';
import { requestJson } from '@/lib/requestJson';

/** Tells the log what became of a proposal. Nobody waits for it. */
export function decideAi(request: string, accepted: boolean): void {
    void requestJson('POST', DecisionController.web.url(request), { accepted });
}

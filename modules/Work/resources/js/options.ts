/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import type { Options } from './types';

const known = new Map<string, Promise<Options | null>>();

/** What the tasks of a project can have, asked for once per page. */
export function projectOptions(project: string): Promise<Options | null> {
    let found = known.get(project);

    if (!found) {
        found = fetch(IssueController.options.url(project), {
            headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? (r.json() as Promise<Options>) : null))
            .catch(() => null);
        known.set(project, found);
        void found.then((o) => o === null && known.delete(project));
        // People and sprints change: only good for a while.
        setTimeout(() => known.delete(project), 60000);
    }

    return found;
}

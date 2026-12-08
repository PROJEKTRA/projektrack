/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { Option, ProjectDetails } from './types';

type Member = ProjectDetails['members'][number];

/**
 * Who may own or work on a work package (S-0942): members of the project who
 * have not left it, each person once.
 */
export function memberChoices(members: Member[], today: string): Option[] {
    const seen = new Set<string>();
    const choices: Option[] = [];

    for (const m of members) {
        if ((m.left_on !== null && m.left_on < today) || seen.has(m.user_id)) {
            continue;
        }

        seen.add(m.user_id);
        choices.push({ value: m.user_id, text: m.name });
    }

    return choices;
}

/** Names of users of the project, in the order of the ids; unknown ids are left out. */
export function namesOf(ids: string[], members: Member[]): string[] {
    const names = new Map(members.map((m) => [m.user_id, m.name]));

    return ids.flatMap((id) => {
        const name = names.get(id);

        return name === undefined ? [] : [name];
    });
}

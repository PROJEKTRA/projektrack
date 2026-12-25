/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** A right as Admin > Roles gets it (App\Authorization\RoleAdministration). */
export type Right = {
    key: string;
    name: string;
    help: string;
    risk: 'none' | 'money' | 'people' | 'outside' | 'final' | 'security';
    sensitive: boolean;
    /** Rights without which it does nothing. */
    needs: string[];
    project: boolean;
    light: boolean;
    two_factor: boolean;
    /** The person who looks at the page may give it. */
    allowed: boolean;
};

export type RightGroup = { key: string; name: string; rights: Right[] };

export type RoleRow = {
    id: string;
    name: string;
    description: string;
    own: boolean;
    portal: boolean;
    people: number;
    two_factor: boolean;
    two_factor_fixed: boolean;
    full: boolean;
    rights: string[];
    change: boolean;
    project: boolean;
};

/**
 * The chosen rights after one was ticked or unticked: a right brings those it
 * does nothing without, and takes along those that do nothing without it.
 */
export function toggleRight(
    chosen: string[],
    rights: Right[],
    key: string,
    on: boolean,
): string[] {
    const known = new Map(rights.map((r) => [r.key, r]));
    const result = new Set(chosen);
    const waiting = [key];

    for (let next = waiting.pop(); next !== undefined; next = waiting.pop()) {
        const current = next;

        if (on) {
            result.add(current);
            waiting.push(
                ...(known.get(current)?.needs ?? []).filter(
                    (n) => known.get(n)?.allowed && !result.has(n),
                ),
            );
        } else {
            result.delete(current);
            waiting.push(
                ...rights
                    .filter(
                        (r) => result.has(r.key) && r.needs.includes(current),
                    )
                    .map((r) => r.key),
            );
        }
    }

    return rights.map((r) => r.key).filter((k) => result.has(k));
}

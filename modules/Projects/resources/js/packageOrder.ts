/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { PackageData } from './types';

type Row = Pick<PackageData, 'id' | 'parent_id'>;

/** The upper edge of a row, its middle, its lower edge. */
export const ZONES = ['before', 'into', 'after'] as const;
export type Zone = (typeof ZONES)[number];

/** A place among the packages below one other: counted from 0, without the one that moves. */
export type Place = { parentId: string | null; place: number };

export function placeOf(rows: Row[], id: string): Place {
    const parentId = rows.find((r) => r.id === id)?.parent_id ?? null;

    return {
        parentId,
        place: rows
            .filter((r) => r.parent_id === parentId)
            .findIndex((r) => r.id === id),
    };
}

/**
 * Where a package goes when it is let go over a row (S-1851); null where it cannot
 * go, below itself, and where it stands already.
 */
export function dropPlace(
    rows: Row[],
    moved: string,
    target: string,
    zone: Zone,
): Place | null {
    for (
        let id: string | null = target;
        id !== null;
        id = rows.find((r) => r.id === id)?.parent_id ?? null
    ) {
        if (id === moved) {
            return null;
        }
    }

    const below = (parentId: string | null) =>
        rows.filter((r) => r.parent_id === parentId && r.id !== moved);
    const { parentId } = placeOf(rows, target);
    const at = below(parentId).findIndex((r) => r.id === target);
    const inside = below(target);
    const place: Place =
        zone === 'before'
            ? { parentId, place: at }
            : zone === 'into'
              ? { parentId: target, place: inside.length }
              : // The next row down is the first one inside, when there is one.
                inside.length > 0
                ? { parentId: target, place: 0 }
                : { parentId, place: at + 1 };
    const now = placeOf(rows, moved);

    return now.parentId === place.parentId && now.place === place.place
        ? null
        : place;
}

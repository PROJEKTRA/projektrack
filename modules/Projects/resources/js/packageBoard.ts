/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { PackageData } from './types';

/*
 * The board of work packages (BL-091). A package is open or closed; whether an
 * open one has begun follows from its booked time and its progress.
 */
export const PACKAGE_COLUMNS = ['new', 'active', 'closed'] as const;
export type PackageColumn = (typeof PACKAGE_COLUMNS)[number];

export function columnOf(p: PackageData): PackageColumn {
    if (p.status === 'closed') {
        return 'closed';
    }

    return p.percent_complete > 0 || p.booked_minutes > 0 ? 'active' : 'new';
}

/** The status a move asks for, or null where the move changes nothing. */
export function statusFor(
    p: PackageData,
    to: PackageColumn,
): 'open' | 'closed' | null {
    if (to === 'closed') {
        return p.status === 'closed' ? null : 'closed';
    }

    // Where a reopened package lands follows from its hours and progress.
    return p.status === 'closed' && columnOf({ ...p, status: 'open' }) === to
        ? 'open'
        : null;
}

/** A package with packages under it only sums them up. */
export function leaves(packages: PackageData[]): PackageData[] {
    const parents = new Set(packages.map((p) => p.parent_id));

    return packages.filter((p) => !parents.has(p.id));
}

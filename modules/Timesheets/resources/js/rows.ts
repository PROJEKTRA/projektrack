/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * A work package stands once on a timesheet, or once for each job of the
 * person where there are several (BL-113).
 */
export type Package = {
    id: string;
    code: string;
    name: string;
    project: string;
    /** The job the row books in; null without one. */
    role_id?: string | null;
    /** Its name, only where the package has several rows. */
    role?: string | null;
    /** The job was taken away: its row holds time and takes no new one. */
    gone?: boolean;
};

/** Without a job the key is the package itself, as everybody without jobs in projects sees it. */
export const rowKey = (packageId: string, roleId?: string | null): string =>
    roleId ? `${packageId}:${roleId}` : packageId;

export const keyOf = (p: Package): string => rowKey(p.id, p.role_id);

/** What a row sends to the server. */
export function booked(key: string): {
    work_package_id: string;
    job_role_id?: string;
} {
    const [work_package_id, job_role_id] = key.split(':');

    return job_role_id ? { work_package_id, job_role_id } : { work_package_id };
}

export const rowText = (p: Package): string =>
    `${p.project}: ${p.code} ${p.name}${p.role ? ` · ${p.role}` : ''}`;

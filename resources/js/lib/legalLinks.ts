/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type OwnLinks = {
    help: string | null;
    legalNotice: string | null;
    privacy: string | null;
    terms: string | null;
};

/** Only the addresses the company entered (S-1884). */
export function legalLinks(
    links: OwnLinks | undefined,
): { label: string; href: string }[] {
    return [
        { label: 'core:links.legal_notice', href: links?.legalNotice },
        { label: 'core:links.privacy', href: links?.privacy },
        { label: 'core:links.terms', href: links?.terms },
    ].filter((link): link is { label: string; href: string } => !!link.href);
}

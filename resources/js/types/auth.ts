/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
export type User = {
    id: string;
    name: string;
    email: string;
    avatar?: string;
    user_type: 'full' | 'light' | 'portal' | 'service';
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    /** When the product tour was finished or skipped (S-1714). */
    tour_seen_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    /** Effective global permissions; for showing or hiding UI only. */
    permissions: string[];
    /** Also what project roles give in at least one project. */
    permissionsAnywhere: string[];
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};

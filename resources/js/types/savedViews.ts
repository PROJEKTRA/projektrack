/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** The parts of the address of a list; own fields stand one level deeper. */
export type Address = Record<string, string | Record<string, string>>;

export type SavedView = {
    id: string;
    name: string;
    shared: boolean;
    own: boolean;
    /** An own one, or a shared one for who manages the settings. */
    removable: boolean;
    tile: boolean;
    address: Address;
};

/** What the server gives the bar above a list. */
export type SavedViewsBar = {
    list: string;
    /** The list without any choice. */
    home: string;
    tiles: boolean;
    views: SavedView[];
    opened: string | null;
};

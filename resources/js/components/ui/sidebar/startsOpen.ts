/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { SIDEBAR_COOKIE_NAME } from './utils';

/** Below this width the menu starts folded until the user opens it. */
const WIDE = 1024;

/**
 * Whether the menu starts open: the saved choice if there is one, else only on a wide screen
 * (a tablet held upright keeps its width for the content).
 */
export function startsOpen(
    served: boolean,
    cookies: string,
    width: number,
): boolean {
    return cookies.includes(`${SIDEBAR_COOKIE_NAME}=`) ? served : width >= WIDE;
}

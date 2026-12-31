/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Pages of the installer (S-1874, S-1875). Served as it is, without a build;
 * every page works without it, with one click more.
 */
const reload = () => window.location.assign('/install');

// The next part of the tables.
document.querySelector('form[data-go-on]')?.requestSubmit();

// A download leaves the page as it was: show that the keys are made.
document
    .querySelector('form[data-then-reload]')
    ?.addEventListener('submit', () => window.setTimeout(reload, 3000));

// Has the line for the scheduler run?
if (document.querySelector('[data-look-again]')) {
    window.setTimeout(reload, 20000);
}

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import base, { E2E_ENV } from './playwright.config';

/*
 * The pictures of the documentation in every language (PRD-HELP-05):
 * `npx playwright test -c playwright.docs.config.ts` writes them to
 * test-results/screens, then `php artisan projektrack:docs <folder>
 * --screens=test-results/screens` builds the website.
 */
export default {
    ...base,
    testDir: 'tests/docs',
    timeout: 300_000,
    webServer: {
        ...base.webServer,
        reuseExistingServer: false,
        timeout: 120_000,
        env: {
            ...E2E_ENV,
            E2E_SEEDER: 'DocsSeeder',
            INERTIA_DEVTOOLS_ENABLED: 'false',
        },
    },
};

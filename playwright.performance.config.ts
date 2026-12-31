/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import base, { E2E_ENV } from './playwright.config';

/*
 * Performance test: `npx playwright test -c playwright.performance.config.ts`.
 * The browser test server with the data of database/seeders/PerformanceSeeder.php.
 * The database can be chosen with DB_CONNECTION (default SQLite).
 */
const env: Record<string, string> = {
    ...E2E_ENV,
    E2E_SEEDER: 'PerformanceSeeder',
    // The budget measures the application as installed. APP_ENV=local would also run the
    // DevTools recorder of Inertia, which no installation runs: it records every prop of a
    // page to disk and took most of the time of the large pages (QA-24).
    INERTIA_DEVTOOLS_ENABLED: 'false',
    // As deploy/docker/compose.yaml. With debug on, Laravel also keeps every query of a page.
    APP_DEBUG: 'false',
    LOG_LEVEL: 'info',
};

if (process.env.DB_CONNECTION && process.env.DB_CONNECTION !== 'sqlite') {
    delete env.DB_CONNECTION;
    delete env.DB_DATABASE;
}

export default {
    ...base,
    testDir: 'tests/performance',
    // 40 rounds over all pages; the pages of 0.31 to 0.35 made them more.
    timeout: 900_000,
    webServer: {
        ...base.webServer,
        reuseExistingServer: false,
        timeout: 300_000,
        env,
    },
};

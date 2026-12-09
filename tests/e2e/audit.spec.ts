/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// BL-004, SEC-34: the audit log is exported by a form post in a real browser.
test('exports the audit log as CSV and Excel', async ({ page }) => {
    await signIn(page, 'audit');
    await page.goto('/admin/audit');
    await expect(page.getByTestId('audit-entries')).toBeVisible();

    for (const format of ['csv', 'xlsx']) {
        const download = page.waitForEvent('download');
        await page.getByTestId(`audit-export-${format}`).click();
        const file = await download;
        expect(file.suggestedFilename()).toMatch(new RegExp(`\\.${format}$`));
        expect(await file.failure()).toBeNull();
        const content = await readFile((await file.path()) as string);
        expect(content.length).toBeGreaterThan(0);

        if (format === 'csv') {
            // The sign-in of this test is in the log.
            expect(content.toString('utf8')).toContain('auth.');
        }
    }
});

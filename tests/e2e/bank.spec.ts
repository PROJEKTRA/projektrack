/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-1727: a CSV statement is imported with columns chosen once, shown as unverified, and its original file can be taken.
// Synthetic data only. The user signs in once: a code is accepted once.
test('a CSV statement is imported with chosen columns and marked unverified', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await signIn(page, 'bank');
    await page.goto('/bank');
    await page.getByRole('link', { name: /E2E account/ }).click();

    await page.locator('[data-test="statement-input"]').setInputFiles({
        name: 'export.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            'Datum;Betrag;Zweck;Name\n03.11.2026;119,00;Payment;Synthetic Customer\n04.11.2026;-40,50;Rent;Landlord\n',
        ),
    });
    const panel = page.locator('[data-test="csv-panel"]');
    await expect(panel).toBeVisible();
    await expect(panel.locator('select').first()).toBeVisible();
    await page.locator('[data-test="csv-go"]').click();

    await expect(
        page.locator('[data-test="unverified"]').first(),
    ).toBeVisible();
    await expect(page.locator('[data-test="unverified"]')).toHaveCount(2);
    await expect(
        page.locator('[data-test="statements"] a').first(),
    ).toBeVisible();
});

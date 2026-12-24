/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-1730: the account page lists whom to pay back and who has no account for it yet. Synthetic data only.
// Whether the person already saved an account depends on the other specs, so both states are accepted.
test('the account page lists the expense to pay back and shows no account number', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await signIn(page, 'banktransfer');
    await page.goto('/bank');
    await page.getByRole('link', { name: /E2E account/ }).click();

    const panel = page.locator('[data-test="transfer-panel"]');
    await expect(panel).toBeVisible();
    await expect(panel.locator('li').first()).toBeVisible();
    // The panel names people and amounts, never the account number of a person.
    await expect(panel).not.toContainText(/[A-Z]{2}\d{2}\s?\d{4}/);
});

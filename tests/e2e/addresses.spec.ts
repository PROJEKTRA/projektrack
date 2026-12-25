/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { confirmWithCode, signIn } from './support';

test('an own address opens nothing before the domain is proved, and says so where it was asked (S-1777)', async ({
    page,
}) => {
    await signIn(page, 'bs');
    await page.goto('/admin/addresses');
    await confirmWithCode(page, 'bs');
    await page.waitForURL('**/admin/addresses');

    await page.locator('input[name=host]').fill('projekti.firma.example');
    await page.locator('[data-test=enter] button').click();
    const claim = page.locator('[data-test="claim-projekti.firma.example"]');
    await expect(claim).toContainText('_verify.projekti.firma.example');

    await claim.getByRole('button', { name: 'Provjeri sada' }).click();
    await expect(claim).toContainText('još nije vidljiv');

    await claim.getByRole('button', { name: 'Ukloni' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Ukloni' })
        .click();
    await expect(claim).toHaveCount(0);
});

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { confirmOnPage, signIn } from './support';

// S-1730: a person saves the account for paying back expenses. The password step comes first, the IBAN is shown
// only with its last four characters. A public example IBAN, synthetic data only.
test('the account for paying back asks the code and shows only its end', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await signIn(page, 'payee');
    await page.goto('/expenses/payee-account');

    await page.locator('input[name="holder"]').fill('E2E Payee');
    await page
        .locator('input[name="iban"]')
        .fill('DE89 3704 0044 0532 0130 00');
    await page.locator('[data-test="payee-save"]').click();
    // A recent confirmation is asked before the change, on the page itself: what was typed is still there.
    await confirmOnPage(page, 'payee');
    await expect(page.locator('input[name="holder"]')).toHaveValue('E2E Payee');
    await page.locator('[data-test="payee-save"]').click();

    await expect(page.locator('[data-test="payee-current"]')).toContainText(
        '3000',
    );
    await expect(page.locator('[data-test="payee-current"]')).not.toContainText(
        'DE89',
    );
});

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { PASSWORD, RECOVERY_CODES, USERS, totp } from './support';

// BL-077: the only administrator lost the phone and moves two-factor sign-in
// to a new one with recovery codes, without another administrator.
test('moves two-factor sign-in to a new phone with recovery codes', async ({
    page,
}) => {
    await page.goto('/login');
    await page.locator('#email').fill(USERS.phone.email);
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('login-button').click();
    await page.waitForURL('**/two-factor-challenge');
    await page.locator('form button[type="button"]').click();
    await page.locator('[name="recovery_code"]').fill(RECOVERY_CODES[0]);
    await page.locator('form button[type="submit"]').click();
    await page.waitForURL('**/dashboard');

    await page.goto('/settings/security');
    await page.locator('#confirm-code').fill(RECOVERY_CODES[1]);
    await page.getByTestId('confirm-password-button').click();
    await page.waitForURL('**/settings/security');

    await page.locator('#new-app-code').fill(RECOVERY_CODES[2]);
    await page.getByTestId('new-authenticator-app').click();

    const dialog = page.getByRole('dialog');
    const key = dialog.locator('input[readonly]');
    await expect(key).toHaveValue(/^[A-Z2-7]{32}$/, { timeout: 20_000 });
    const secret = await key.inputValue();
    await dialog.getByRole('button').first().click();
    await dialog.locator('#otp').pressSequentially(totp(secret));
    await dialog.locator('button[type="submit"]').click();
    await expect(dialog).toBeHidden({ timeout: 20_000 });

    // Ten new recovery codes, shown once.
    await expect(page.getByTestId('recovery-codes-shown-once')).toBeVisible({
        timeout: 20_000,
    });

    // The new app signs in from now on.
    await page.context().clearCookies();
    await page.goto('/login');
    await page.locator('#email').fill(USERS.phone.email);
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('login-button').click();
    await page.waitForURL('**/two-factor-challenge');
    await page
        .locator('#otp')
        .pressSequentially(totp(secret, Date.now() + 30_000));
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL('**/dashboard');
});

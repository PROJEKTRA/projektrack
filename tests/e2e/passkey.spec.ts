/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { BASE_URL } from '../../playwright.config';
import { confirmWithCode, RECOVERY_CODES, sideways, signIn } from './support';

test.use({
    // Devices make no passkey for an address of numbers.
    baseURL: `http://company.localhost:${new URL(BASE_URL).port}`,
    viewport: { width: 768, height: 1024 },
});

// A device of the browser itself, so key, address and question are real (S-1802).
test('a passkey is made, signs in without password and code, and confirms', async ({
    page,
    context,
}) => {
    test.slow();
    const device = await context.newCDPSession(page);
    await device.send('WebAuthn.enable');
    await device.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });

    await signIn(page, 'passkey');
    await page.goto('/settings/security');
    await confirmWithCode(page, 'passkey');
    await page.waitForURL('**/settings/security');
    await page.getByTestId('add-passkey').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Poslovni laptop');
    await dialog.locator('[type="submit"]').click();
    // A new way to sign in asks again who one is, although it was just confirmed.
    await page.locator('#confirm-again').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await dialog.locator('[type="submit"]').click();
    await expect(page.getByTestId('passkey')).toContainText('Poslovni laptop');
    await expect(dialog).toHaveCount(0);
    await page.getByTestId('passkeys').scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'test-results/zz-0-26/passkeys.png' });
    expect(await sideways(page)).toBeLessThanOrEqual(0);

    await context.clearCookies();
    await page.goto('/login');
    await page.getByTestId('passkey-button').waitFor();
    await page.screenshot({ path: 'test-results/zz-0-26/login.png' });
    await page.getByTestId('passkey-button').click();
    await page.waitForURL('**/dashboard');

    await page.goto('/settings/security');
    await page.getByTestId('passkey-button').waitFor();
    await page.screenshot({ path: 'test-results/zz-0-26/confirm.png' });
    await page.getByTestId('passkey-button').click();
    await page.waitForURL('**/settings/security');
    page.on('dialog', (question) => void question.accept());
    await page.getByTestId('remove-passkey').click();
    await expect(page.getByTestId('passkey')).toHaveCount(0);
});

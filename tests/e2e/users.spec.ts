/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { PASSWORD, signIn } from './support';

// BL-071: the first employee. An administrator invites a person with a role;
// the invitation stays open and can be sent again until it is used.
test('invites the first employee and can send the invitation again', async ({
    page,
}) => {
    await signIn(page, 'users');
    await page.goto('/admin/users');
    // Admin > Users asks for the password first and comes back.
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('confirm-password-button').click();
    await page.waitForURL('**/admin/users');

    await page.getByTestId('invite').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Prvi Zaposlenik');
    await dialog.locator('[name="email"]').fill('prvi@example.test');
    await dialog.getByRole('checkbox').first().check();
    await page.getByTestId('dialog-save').click();

    const row = page.getByRole('row').filter({ hasText: 'prvi@example.test' });
    await expect(row).toBeVisible();
    await expect(row.getByTestId('reinvite')).toBeVisible();
});

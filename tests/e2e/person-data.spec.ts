// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { expect, test } from '@playwright/test';
import { confirmWithCode, RECOVERY_CODES, signIn } from './support';

// S-1765, S-1766: the data of somebody who left as a file, then the name removed, on a tablet held upright.
test('gives out the data of a person who left and removes the name', async ({
    page,
}) => {
    test.slow();
    await page.setViewportSize({ width: 768, height: 1024 });
    await signIn(page, 'people');
    await page.goto('/admin/users');
    await page
        .getByRole('row')
        .filter({ hasText: 'E2E Leaver' })
        .getByTestId('more')
        .click();
    await page.getByTestId('person-data').click();
    // The sign-in opened the list, but the data of a person asks once (S-2150).
    await confirmWithCode(page, 'people');
    await page.waitForURL('**/data');

    const file = page.waitForEvent('download');
    await page.getByTestId('export-person').click();
    expect((await file).suggestedFilename()).toMatch(/\.zip$/);

    // The name has to be kept for years, so a reason is asked for; nothing sticks out.
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth - window.innerWidth,
        ),
    ).toBeLessThanOrEqual(0);
    await page.locator('[name="reason"]').fill('Asked in writing');
    await page.locator('[name="name"]').fill('E2E Leaver');
    await page.getByTestId('anonymize-person').click();
    // Changing people asks every time; a recovery code, the next code of the app is used up.
    await page.locator('#confirm-again').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await page.getByTestId('anonymize-person').click();

    // The list has the person without the name; their page says why.
    await page.waitForURL('**/admin/users');
    await expect(page.locator('main')).not.toContainText('E2E Leaver');
    await page
        .getByRole('row')
        .filter({ hasText: 'Bivša osoba 1' })
        .getByTestId('more')
        .click();
    await page.getByTestId('person-data').click();
    await expect(page.getByTestId('person-anonymous')).toContainText(
        'Asked in writing',
    );
});

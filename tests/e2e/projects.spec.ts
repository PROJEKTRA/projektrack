/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-0940, S-0942: a project with nested work packages and a contract.
test('creates a project and structures it', async ({ page }) => {
    await signIn(page, 'projects');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    await field('name').fill('GG Operations');
    await field('budget_minutes').fill('300');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);

    for (const name of ['Consulting', 'Backend']) {
        await page.getByTestId('new-package').click();
        await field('name').fill(name);
        await page.getByTestId('dialog-save').click();
        await expect(
            page
                .locator('[data-test^="package-row-"]')
                .filter({ hasText: name }),
        ).toBeVisible();
    }

    const backend = page
        .locator('[data-test^="package-row-"]')
        .filter({ hasText: 'Backend' });
    await expect(backend).toContainText('2');
    await backend
        .getByRole('button', { name: 'Pomjeri pod paket iznad' })
        .click();
    await expect(backend).toContainText('1.1');
    // The message above the list moves the rows down: measure after it.
    await expect(page.getByTestId('package-moved')).toContainText('1.1');

    // S-1851: with the pointer to the top level before the other one, and back with one press.
    const grip = backend.getByTestId('package-grip');
    const from = (await grip.boundingBox())!;
    const onto = (await page.getByTestId('package-row-1').boundingBox())!;
    await page.mouse.move(from.x + 10, from.y + 10);
    await page.mouse.down();
    await page.mouse.move(onto.x + 60, onto.y + onto.height / 2, { steps: 4 });
    await page.mouse.move(onto.x + 60, onto.y + 4, { steps: 4 });
    await expect(page.getByTestId('drop-mark')).toBeVisible();
    await page.mouse.up();
    await expect(page.getByTestId('package-moved')).toHaveText(
        'Backend je sada 1.',
    );
    await expect(page.getByTestId('package-row-2')).toContainText('Consulting');
    await page.getByTestId('undo-move').click();
    await expect(page.getByTestId('package-row-1.1')).toContainText('Backend');
    await expect(page.getByTestId('undo-move')).toHaveCount(0);

    await page.getByTestId('new-contract').click();
    await field('number').fill('SOW-2026-03');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByText('SOW-2026-03')).toBeVisible();
});

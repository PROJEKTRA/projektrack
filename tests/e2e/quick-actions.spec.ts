/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-1742: a quick action of the dashboard opens the real dialog at once, and the address is clean afterwards.
test('the quick action opens the dialog of a new invoice and the status tabs keep the list', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await signIn(page, 'invoices');
    await page.goto('/dashboard');

    const actions = page.getByTestId('quick-actions');
    await expect(actions).toBeVisible();
    await actions.getByTestId('quick-invoices:dashboard.write').click();

    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.getByTestId('kind-free')).toBeVisible();
    await expect(page).toHaveURL(/\/invoices$/);

    await page.keyboard.press('Escape');
    await page.getByTestId('status-draft').click();
    await expect(page).toHaveURL(/status=draft/);
    await expect(page.getByTestId('status-draft')).toHaveAttribute(
        'aria-current',
        'page',
    );

    // A new expense: the receipt takes the left half, the details stand on the right; upright it comes first.
    await page.goto('/expenses?new=1');
    const drop = page.getByRole('dialog').getByTestId('file-drop');
    const type = page.getByRole('dialog').locator('[name="type"]');
    await expect(drop).toBeVisible();
    let file = (await drop.boundingBox())!;
    let first = (await type.boundingBox())!;
    expect(file.x + file.width).toBeLessThanOrEqual(first.x);
    expect(file.height).toBeGreaterThan(250);

    await page.setViewportSize({ width: 768, height: 1024 });
    file = (await drop.boundingBox())!;
    first = (await type.boundingBox())!;
    expect(file.y + file.height).toBeLessThanOrEqual(first.y);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth - window.innerWidth,
        ),
    ).toBeLessThanOrEqual(0);
});

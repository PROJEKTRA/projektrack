/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// BL-098: a card dragged into another row takes what that row stands for.
test('a card dragged into another row takes the priority of that row', async ({
    page,
}) => {
    await signIn(page, 'work');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Board rows');
    await dialog.locator('[name="budget_minutes"]').fill('60');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();

    await page.goto(`/tasks/projects/${project}/board`);
    for (const [title, priority] of [
        ['Card high', 'high'],
        ['Card low', 'low'],
    ]) {
        await page
            .getByRole('button', { name: 'Novi zadatak' })
            .first()
            .click();
        const form = page.getByRole('dialog');
        await form.locator('[name="title"]').fill(title);
        await form.locator('[name="priority"]').selectOption(priority);
        await page.getByTestId('dialog-save').click();
        await expect(
            page.getByTestId('card').filter({ hasText: title }),
        ).toBeVisible();
    }

    await page.locator('[name="lanes"]').selectOption('priority');
    const high = page.locator('[data-cell="high-0"]');
    const low = page.locator('[data-cell="low-0"]');
    await expect(high.getByTestId('card')).toHaveCount(1);
    await expect(low.getByTestId('card')).toHaveCount(1);

    await low.getByTestId('card').dragTo(high);

    // The card is in the row of the priority it was dropped on, and stays there after a reload.
    await expect(high.getByTestId('card')).toHaveCount(2);
    await page.reload();
    await page.locator('[name="lanes"]').selectOption('priority');
    await expect(
        page
            .locator('[data-cell="high-0"]')
            .getByTestId('card')
            .filter({ hasText: 'Card low' }),
    ).toBeVisible();
});

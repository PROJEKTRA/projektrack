/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { devices, expect, test } from '@playwright/test';
import { signIn } from './support';

// BL-098: a card dragged into another row takes what that row stands for.
test('a card dragged into another row takes the priority of that row', async ({
    browser,
    page,
}) => {
    test.slow();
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

    // The same with a finger on a phone (BL-091): into another row and a column
    // beside the screen, so the row under the finger has to move on.
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    const form = page.getByRole('dialog');
    await form.locator('[name="title"]').fill('Card touch');
    await form.locator('[name="priority"]').selectOption('low');
    await page.getByTestId('dialog-save').click();
    await expect(
        page.getByTestId('card').filter({ hasText: 'Card touch' }),
    ).toBeVisible();

    const phone = await browser.newContext({
        ...devices['Pixel 7'],
        storageState: await page.context().storageState(),
    });
    const mobile = await phone.newPage();
    await mobile.goto(`/tasks/projects/${project}/board`);
    await mobile.locator('[name="lanes"]').selectOption('priority');

    const session = await phone.newCDPSession(mobile);
    const finger = (type: 'touchStart' | 'touchMove', x: number, y: number) =>
        session.send('Input.dispatchTouchEvent', {
            type,
            touchPoints: [{ x, y }],
        });
    const card = mobile.getByTestId('card').filter({ hasText: 'Card touch' });
    await card.scrollIntoViewIfNeeded();
    // The line under the title: no link and no control to start a drag on.
    const line = (await card.locator('p').first().boundingBox())!;
    await finger(
        'touchStart',
        line.x + line.width / 2,
        line.y + line.height / 2,
    );
    await expect(card).toHaveClass(/opacity-60/);

    const done = mobile.locator('[data-cell="high-2"]');
    const { width, height } = mobile.viewportSize()!;
    await expect(async () => {
        const box = (await done.boundingBox())!;
        const y = Math.min(Math.max(box.y + 40, 10), height - 10);
        // Over the row first, then on to the edge, as a finger travels.
        await finger('touchMove', width / 2, y);

        if (box.x + 60 > width - 30) {
            await finger('touchMove', width - 10, y);
        }

        expect(box.x + 60).toBeLessThanOrEqual(width - 30);
        await finger('touchMove', box.x + 60, y);
    }).toPass({ intervals: [50], timeout: 30_000 });
    await session.send('Input.dispatchTouchEvent', {
        type: 'touchEnd',
        touchPoints: [],
    });

    const moved = done.getByTestId('card').filter({ hasText: 'Card touch' });
    await expect(moved).toBeVisible();
    await mobile.reload();
    await mobile.locator('[name="lanes"]').selectOption('priority');
    await expect(moved).toBeVisible();
    await phone.close();
});

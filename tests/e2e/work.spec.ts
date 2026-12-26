/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { devices, expect, test } from '@playwright/test';
import type { BrowserContextOptions } from '@playwright/test';
import { fingerOn, signIn } from './support';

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

    // The same with a finger (BL-091). On a phone a column stands beside the
    // screen, so the row under the finger has to move on. On a tablet, upright
    // and turned, the three columns fit.
    const add = async (title: string) => {
        await page
            .getByRole('button', { name: 'Novi zadatak' })
            .first()
            .click();
        const form = page.getByRole('dialog');
        await form.locator('[name="title"]').fill(title);
        await form.locator('[name="priority"]').selectOption('low');
        await page.getByTestId('dialog-save').click();
        await expect(
            page.getByTestId('card').filter({ hasText: title }),
        ).toBeVisible();
    };

    /* Holds the card with a finger and carries it into the cell. */
    const carry = async (
        screen: BrowserContextOptions,
        title: string,
        cell: string,
        fits: boolean,
    ) => {
        const context = await browser.newContext({
            ...screen,
            storageState: await page.context().storageState(),
        });
        const held = await context.newPage();
        await held.goto(`/tasks/projects/${project}/board`);
        await held.locator('[name="lanes"]').selectOption('priority');

        const done = held.locator(`[data-cell="${cell}"]`);
        await expect(done).toBeAttached();
        const rows = held.locator('div:has(> [data-test="column"])');
        const beside = await rows.evaluateAll((all) =>
            all.some((row) => row.scrollWidth > row.clientWidth),
        );
        expect(beside).toBe(!fits);

        // A tablet held sideways keeps the filters in one row: the cards come up.
        if (screen.viewport?.width === 1024) {
            const top = async (name: string) =>
                (await held.locator(`[name="${name}"]`).boundingBox())!.y;
            expect(await top('lanes')).toBeCloseTo(
                await top('board-search'),
                -1,
            );
        }

        const session = await context.newCDPSession(held);
        const finger = (
            type: 'touchStart' | 'touchMove',
            x: number,
            y: number,
        ) =>
            session.send('Input.dispatchTouchEvent', {
                type,
                touchPoints: [{ x, y }],
            });
        const card = held.getByTestId('card').filter({ hasText: title });
        await card.scrollIntoViewIfNeeded();
        // The line under the title: no link and no control to start a drag on.
        const line = (await card.locator('p').first().boundingBox())!;
        await finger(
            'touchStart',
            line.x + line.width / 2,
            line.y + line.height / 2,
        );
        await expect(card).toHaveClass(/opacity-60/);

        const { width, height } = held.viewportSize()!;
        await expect(async () => {
            const box = (await done.boundingBox())!;
            const y = Math.min(Math.max(box.y + 40, 10), height - 10);
            // Over the row first, then on to the edge, as a finger travels.
            await finger('touchMove', width / 2, y);

            if (box.x + 60 > width - 30) {
                await finger('touchMove', width - 10, y);
            }

            expect(box.x + 60).toBeLessThanOrEqual(width - 30);
            expect(box.y + 40).toBe(y);
            await finger('touchMove', box.x + 60, y);
        }).toPass({ intervals: [50], timeout: 30_000 });
        await session.send('Input.dispatchTouchEvent', {
            type: 'touchEnd',
            touchPoints: [],
        });

        const moved = done.getByTestId('card').filter({ hasText: title });
        await expect(moved).toBeVisible();
        await held.reload();
        await held.locator('[name="lanes"]').selectOption('priority');
        await expect(moved).toBeVisible();
        await context.close();
    };

    const tablet = (width: number, height: number) => ({
        viewport: { width, height },
        hasTouch: true,
        isMobile: true,
    });

    await add('Card touch');
    await carry(devices['Pixel 7'], 'Card touch', 'high-2', false);

    await add('Card tablet');
    await carry(tablet(768, 1024), 'Card high', 'low-1', true);
    await carry(tablet(1024, 768), 'Card tablet', 'high-1', true);

    // In the calendar a finger gives a task another day; a tablet shows the
    // whole week.
    const month = new Date().toISOString().slice(0, 7);
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    const dated = page.getByRole('dialog');
    await dated.locator('[name="title"]').fill('Card dated');
    await dated.locator('[name="due_date"]').fill(`${month}-10`);
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('dialog-save')).toBeHidden();

    const upright = await browser.newContext({
        ...tablet(768, 1024),
        storageState: await page.context().storageState(),
    });
    const calendar = await upright.newPage();
    await calendar.goto(`/tasks?view=calendar&month=${month}`);
    const day = calendar.getByTestId(`day-${month}-17`);
    const task = calendar.getByRole('link', { name: /Card dated/ });
    await expect(task).toBeVisible();
    expect(
        await calendar
            .locator('table')
            .evaluate((e) => e.scrollWidth - e.parentElement!.clientWidth),
    ).toBeLessThanOrEqual(0);

    // The card at the top of the screen, so that the day it is carried to, one
    // week below, is on the screen as well: a finger cannot leave the screen.
    await task.evaluate((e) => e.scrollIntoView({ block: 'start' }));
    const from = (await task.boundingBox())!;
    const touches = await upright.newCDPSession(calendar);
    await touches.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [
            { x: from.x + from.width / 2, y: from.y + from.height / 2 },
        ],
    });
    await calendar.waitForTimeout(600);
    const to = (await day.boundingBox())!;
    await touches.send('Input.dispatchTouchEvent', {
        type: 'touchMove',
        touchPoints: [{ x: to.x + to.width / 2, y: to.y + to.height / 2 }],
    });
    await touches.send('Input.dispatchTouchEvent', {
        type: 'touchEnd',
        touchPoints: [],
    });
    await expect(day.getByRole('link', { name: /Card dated/ })).toBeVisible();
    await calendar.reload();
    await expect(day.getByRole('link', { name: /Card dated/ })).toBeVisible();
    await upright.close();
});

// BL-105: who works on a task, how soon and until when are set in the panel
// beside the list, on a tablet upright and held sideways.
test('the panel of a task takes a priority and a due date', async ({
    page,
}) => {
    test.slow();
    await page.setViewportSize({ width: 768, height: 1024 });
    await signIn(page, 'panel');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Panel fields');
    await dialog.locator('[name="budget_minutes"]').fill('60');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();

    await page.goto(`/tasks?project=${project}`);
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    const form = page.getByRole('dialog');
    await form.locator('[name="title"]').fill('Set beside');
    await page.getByTestId('dialog-save').click();
    await page.getByRole('link', { name: /Set beside/ }).click();

    const panel = page.getByTestId('task-panel');
    const priority = panel.locator('[name="priority"]');
    const date = panel.locator('[name="due_date"]');
    // Without waiting in between: the second save follows the first.
    await priority.selectOption('high');
    await date.fill('2027-03-15');
    await date.press('Enter');
    const saved = page.waitForResponse(
        (r) =>
            r.request().method() === 'PATCH' &&
            (r.request().postData() ?? '').includes('assignee_id'),
    );
    await panel.locator('[name="assignee"]').selectOption({ index: 1 });
    await saved;
    await page.setViewportSize({ width: 1024, height: 768 });
    await page.reload();
    await expect(priority).toHaveValue('high');
    await expect(date).toHaveValue('15.03.2027');
    await expect(panel.locator('[name="assignee"]')).not.toHaveValue('');

    // The date of this task does not follow to one without a date.
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    await form.locator('[name="title"]').fill('Without a date');
    await page.getByTestId('dialog-save').click();
    await page.getByRole('link', { name: /Without a date/ }).click();
    await expect(date).toHaveValue('');
    await page.keyboard.press('Escape');
    await page.getByRole('link', { name: /Set beside/ }).click();
    await expect(date).toHaveValue('15.03.2027');
    await page.keyboard.press('Escape');
    await page.getByRole('link', { name: /Without a date/ }).click();
    await expect(date).toHaveValue('');
});

// A bar of the timeline follows the finger, on a tablet upright and held sideways.
test('a task is moved in the timeline with a finger', async ({
    browser,
    page,
}) => {
    test.slow();
    await signIn(page, 'gantt');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Finger plan');
    await dialog.locator('[name="budget_minutes"]').fill('60');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();
    await page.goto(`/tasks?project=${project}`);
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    await dialog.locator('[name="title"]').fill('Follow me');
    await dialog
        .locator('[name="due_date"]')
        .fill(new Date(Date.now() + 5 * 86_400_000).toISOString().slice(0, 10));
    await page.getByTestId('dialog-save').click();
    await expect(page.getByRole('link', { name: /Follow me/ })).toBeVisible();

    for (const viewport of [
        { width: 768, height: 1024 },
        { width: 1024, height: 768 },
    ]) {
        const context = await browser.newContext({
            viewport,
            hasTouch: true,
            isMobile: true,
            storageState: await page.context().storageState(),
        });
        const tablet = await context.newPage();
        await tablet.goto(`/tasks?project=${project}&view=timeline`);
        const finger = await fingerOn(context, tablet);
        const bar = tablet.locator('[data-test^="bar-"] rect').first();
        // The names stay at the left edge and would cover it.
        await bar.evaluate((el) =>
            el.scrollIntoView({ block: 'nearest', inline: 'end' }),
        );
        const from = (await bar.boundingBox())!;
        const x = from.x + from.width / 2;
        const y = from.y + from.height / 2;
        const moved = tablet.waitForResponse(
            (r) => r.request().method() === 'PATCH',
            { timeout: 15_000 },
        );
        await finger('touchStart', x, y);
        for (const by of [15, 40, 70, 100]) {
            await finger('touchMove', x - by, y + by / 10);
        }
        await finger('touchEnd');
        await moved;
        await expect
            .poll(async () => from.x - (await bar.boundingBox())!.x)
            .toBeGreaterThan(60);
        await context.close();
    }
});

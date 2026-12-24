/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { DatabaseSync } from 'node:sqlite';
import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { E2E_ENV } from '../../playwright.config';
import { lowControls, sideways, signIn } from './support';

// S-1750: a person with two job roles in a project (E2eSeeder) books on a task in the role of the day.
// Synthetic data only.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

const SHOTS = 'test-results/zz-tasks';

/** The job role the time entries with this note were booked in: no page of the person names it. */
function bookedIn(note: string): string[] {
    const database = new DatabaseSync(E2E_ENV.DB_DATABASE, {
        readOnly: true,
        timeout: 5_000,
    });

    try {
        return database
            .prepare(
                'select r.name as name from time_entries t join job_roles r on r.id = t.job_role_id where t.description like ? order by t.id',
            )
            .all(`%${note}`)
            .map((row) => String(row.name));
    } finally {
        database.close();
    }
}

/** Whether a finger in the middle of it reaches it. */
const hit = (what: Locator): Promise<string> =>
    what.evaluate((e) => {
        const { x, y, width, height } = e.getBoundingClientRect();
        const at = document.elementFromPoint(x + width / 2, y + height / 2);

        return at && e.contains(at)
            ? 'free'
            : `covered by <${at?.tagName.toLowerCase()}>`;
    });

test('time on a task is booked in the job role the person chooses (S-1750)', async ({
    browser,
    page,
}) => {
    test.slow();
    await signIn(page, 'taskrole');
    const stamp = Date.now().toString(36);

    await page.goto('/tasks');
    await page.getByRole('button', { name: 'Novi zadatak' }).first().tap();
    const dialog = page.getByRole('dialog');
    const project = dialog.locator('[name="project"]');
    await project.selectOption(
        await project
            .locator('option', { hasText: 'Two roles project' })
            .getAttribute('value'),
    );
    await dialog.locator('[name="title"]').fill(`Obuka ${stamp}`);
    const pack = dialog.locator('[name="work_package_id"]');
    await pack.selectOption(
        await pack
            .locator('option', { hasText: 'Rollout' })
            .getAttribute('value'),
    );
    await page.getByTestId('dialog-save').tap();
    await expect(dialog).toBeHidden();
    await page.goto('/tasks');
    // The link opens the panel beside the list; its way to the page of the task has the booking.
    await page
        .getByRole('link', { name: `Obuka ${stamp}` })
        .first()
        .tap();
    const panel = page.getByTestId('task-panel');

    // S-1755: a name is chosen after "@", and the list is not cut off by the panel.
    const comment = panel.locator('textarea[name="body"]');
    await comment.tap();
    await comment.pressSequentially('Vidi @');
    const offer = panel.getByRole('listbox').getByRole('option').first();
    await expect(offer).toBeVisible();
    expect(await hit(offer), 'the name offered in the panel').toBe('free');
    await page.screenshot({ path: `${SHOTS}/mention-1024.png` });
    const name = (await offer.innerText()).trim();
    await offer.tap();
    await expect(comment).toHaveValue(`Vidi @${name} `);
    await expect(panel.getByRole('listbox').getByRole('option')).toHaveCount(0);

    // S-1756: started in the panel, stopped on the page of the task.
    await panel.getByTestId('task-timer-start').tap();
    await expect(panel.getByRole('timer')).toHaveText('0:00');
    await panel.getByRole('link', { name: 'Otvori cijeli zadatak' }).tap();
    await page.waitForURL(/\/tasks\/[0-9a-z]{26}$/i);

    await expect(page.getByRole('timer')).toBeVisible();
    await page.screenshot({
        path: `${SHOTS}/task-timer-1024.png`,
        fullPage: true,
    });
    await page.getByTestId('task-timer-stop').tap();
    await expect(page.getByText('Manje od minute')).toBeVisible();
    await expect(page.getByTestId('task-timer-start')).toBeVisible();

    const role = page.locator('[name="job_role_id"]');
    await expect(role).toBeVisible();
    await expect(role.locator('option')).toHaveText([
        'E2E Consultant',
        'E2E Trainer',
    ]);
    // The usual one stands there, so who books in it chooses nothing.
    await expect(role.locator('option:checked')).toHaveText('E2E Consultant');

    // Held sideways: the form stays inside its column, so nothing covers its button.
    await page.screenshot({
        path: `${SHOTS}/task-role-1024.png`,
        fullPage: true,
    });
    const button = page.getByTestId('book');
    await button.scrollIntoViewIfNeeded();
    expect
        .soft(await hit(button), 'the booking button at 1024 x 768')
        .toBe('free');

    // Held upright.
    await page.setViewportSize({ width: 768, height: 1024 });
    expect.soft(await sideways(page), 'task').toBeLessThanOrEqual(0);
    expect
        .soft(
            await lowControls(page.locator('form').filter({ has: button })),
            'booking',
        )
        .toEqual([]);
    const book = async (hours: string, note: string) => {
        await page.locator('[name="hours"]').fill(hours);
        await page.locator('[name="note"]').fill(note);
        await button.tap();
        await expect(
            page.getByRole('listitem').filter({ hasText: note }),
        ).toHaveCount(1);
    };
    await book('1', `obicno ${stamp}`);
    await role.selectOption({ label: 'E2E Trainer' });
    await page.locator('[name="hours"]').fill('0:30');
    await page.screenshot({
        path: `${SHOTS}/task-role-768.png`,
        fullPage: true,
    });
    await book('0:30', `obuka ${stamp}`);

    expect(bookedIn(`obicno ${stamp}`)).toEqual(['E2E Consultant']);
    expect(bookedIn(`obuka ${stamp}`)).toEqual(['E2E Trainer']);
    await page.reload();
    await expect(
        page.getByRole('listitem').filter({ hasText: `obuka ${stamp}` }),
    ).toContainText('0:30');

    // S-1757: kept with its columns and sorting, and the same on another device.
    const heads = (on: Page) =>
        on.locator('thead [data-test^="sort-"]').allInnerTexts();
    await page.goto('/tasks');
    await page.getByTestId('columns').tap();
    await page.getByTestId('column-priority').tap();
    await page.keyboard.press('Escape');
    await page.getByTestId('sort-due_date').tap();
    await expect(page).toHaveURL(/sort=due/);
    const wanted = await heads(page);
    await page.getByTestId('keep-filter').tap();
    await dialog.locator('[name="name"]').fill(`Pogled ${stamp}`);
    await page.screenshot({ path: `${SHOTS}/keep-filter-768.png` });
    await page.getByTestId('dialog-save').tap();
    await expect(dialog).toBeHidden();

    const other = await browser.newContext({
        viewport: { width: 1024, height: 768 },
        hasTouch: true,
        storageState: { ...(await page.context().storageState()), origins: [] },
    });
    const device = await other.newPage();
    await device.goto('/tasks');
    expect(await heads(device)).not.toEqual(wanted);
    await device
        .locator('[name="filter"]')
        .selectOption({ label: `Pogled ${stamp}` });
    await expect(device).toHaveURL(/kept=/);
    expect(await heads(device)).toEqual(wanted);
    await expect(
        device.locator('th[aria-sort="ascending"]', {
            has: device.getByTestId('sort-due_date'),
        }),
    ).toBeVisible();
    await expect(device.getByTestId('keep-filter')).toHaveCount(0);

    // Sorted another way it is offered as a change; the kept one stays as it was.
    await device.getByTestId('sort-title').tap();
    await expect(device.getByTestId('keep-filter')).toBeVisible();
    await device.screenshot({ path: `${SHOTS}/kept-filter-1024.png` });
    await device.goto('/tasks');
    await device
        .locator('[name="filter"]')
        .selectOption({ label: `Pogled ${stamp}` });
    await expect(device).toHaveURL(/sort=due/);
    await other.close();
});

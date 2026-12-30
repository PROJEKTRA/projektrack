/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Browser, Page } from '@playwright/test';
import { seededVacationDay, signIn } from './support';
import type { TestUser } from './support';

// Pages of release 0.16 that had no browser test: own fields on projects (BL-052),
// the portfolio (BL-053), the history of a project (BL-056), the task beside the
// list with the quick line, and the team calendar over three months. Every page
// has its own administrator (a) and its own viewer (v) without budget rights,
// because a code of the authenticator app is accepted only once.

/** A project made in the dialog, as the other specs do; returns its id. */
async function startProject(page: Page, name: string): Promise<string> {
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill(name);
    await dialog.locator('[name="budget_minutes"]').fill('60');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);

    return page.url().split('/').pop()!;
}

/** Another person in a window of their own. */
async function other(browser: Browser, who: TestUser): Promise<Page> {
    const page = await (await browser.newContext()).newPage();
    await signIn(page, who);

    return page;
}

/** How far the page itself reaches past the screen sideways; 0 when it fits. */
const overflow = (page: Page) =>
    page.evaluate(() =>
        Math.max(0, document.documentElement.scrollWidth - window.innerWidth),
    );

// BL-052: the company defines its own fields, fills them on a project and sees them
// in the list; a restricted field is for those who may see the budget.
test('own fields: defined, filled, listed, and restricted for a viewer', async ({
    page,
    browser,
}) => {
    test.slow();
    const stamp = Date.now().toString(36);
    const centre = `Cost centre ${stamp}`;
    const secret = `Secret code ${stamp}`;
    const project = `Fields page ${stamp}`;

    await signIn(page, 'p16fa');
    await page.goto('/projects');
    await page.getByTestId('own-fields').click();
    await expect(page).toHaveURL(/\/projects\/fields$/);

    // Fields of an earlier run may stand; the new ones come last.
    const cards = page.getByTestId('project-field');
    const before = await cards.count();
    for (const [at, name] of [centre, secret].entries()) {
        await page.getByTestId('add-field').click();
        const card = cards.nth(before + at);
        await card.locator(`[name="fields.${before + at}.name"]`).fill(name);
        await card.getByLabel('Prikaži kao kolonu u listi projekata').check();

        if (name === secret) {
            await card.getByLabel(/Ograničeno: samo/).check();
        }
    }
    const saved = page.waitForResponse(
        (r) =>
            r.request().method() === 'PUT' &&
            r.url().endsWith('/projects/fields'),
    );
    await page.getByTestId('save-fields').click();
    await saved;
    // A second save on the page that is still open changes the new fields, it does not make them again.
    const first = page.locator(`[name="fields.${before}.name"]`);
    await expect(page.getByTestId('save-fields')).toBeEnabled();
    await first.fill(`${centre} x`);
    await first.fill(centre);
    const second = page.waitForRequest(
        (r) => r.method() === 'PUT' && r.url().endsWith('/projects/fields'),
    );
    await page.getByTestId('save-fields').click();
    const sent = (await second).postDataJSON() as {
        fields: { id: string | null }[];
    };
    expect(sent.fields.every((f) => Boolean(f.id))).toBe(true);
    await (await second).response();
    await page.reload();
    await expect(page.locator(`[name="fields.${before}.name"]`)).toHaveValue(
        centre,
    );
    await expect(
        page.locator(`[name="fields.${before + 1}.name"]`),
    ).toHaveValue(secret);

    // Filled on a project; both values stand on its page.
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill(project);
    await dialog.locator('[name="budget_minutes"]').fill('60');
    await dialog.getByLabel(centre).fill(`CC-${stamp}`);
    await dialog.getByLabel(secret).fill(`SEC-${stamp}`);
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const values = page.getByTestId('own-field-values');
    await expect(values).toContainText(centre);
    await expect(values).toContainText(`CC-${stamp}`);
    await expect(values).toContainText(`SEC-${stamp}`);
    const url = page.url();

    // In the list: a column of each field marked for it, with the value in the row.
    await page.goto('/projects');
    await expect(
        page.getByRole('columnheader', { name: centre }),
    ).toBeVisible();
    await expect(
        page.getByRole('columnheader', { name: secret }),
    ).toBeVisible();
    const row = page.getByRole('row').filter({ hasText: project });
    await expect(row).toContainText(`CC-${stamp}`);
    await expect(row).toContainText(`SEC-${stamp}`);

    // A viewer without projects.budget.view sees the project and the open field, not the restricted one.
    const viewer = await other(browser, 'p16fv');
    await viewer.goto('/projects');
    await expect(
        viewer.getByRole('columnheader', { name: centre }),
    ).toBeVisible();
    await expect(
        viewer.getByRole('row').filter({ hasText: project }),
    ).toContainText(`CC-${stamp}`);
    await expect(
        viewer.getByRole('columnheader', { name: secret }),
    ).toHaveCount(0);
    await expect(viewer.getByText(`SEC-${stamp}`)).toHaveCount(0);
    await viewer.goto(url);
    await expect(viewer.getByTestId('own-field-values')).toContainText(
        `CC-${stamp}`,
    );
    await expect(viewer.getByText(`SEC-${stamp}`)).toHaveCount(0);
    await expect(viewer.getByText(secret)).toHaveCount(0);
    // The page of the definitions is for the settings only.
    expect((await viewer.goto('/projects/fields'))?.status()).toBe(403);
    await viewer.context().close();

    // Removed again, so the dialogs of the other tests stay as they were.
    await page.goto('/projects/fields');
    for (const name of [centre, secret]) {
        await page
            .getByRole('button', { name: `Ukloni polje ${name}` })
            .click();
    }
    const removed = page.waitForResponse(
        (r) =>
            r.request().method() === 'PUT' &&
            r.url().endsWith('/projects/fields'),
    );
    await page.getByTestId('save-fields').click();
    await removed;
    await page.reload();
    await expect(cards).toHaveCount(before);
});

// BL-053 and BL-124: the portfolio shows health and the share of the budget used
// only to those who may see the budget.
test('portfolio: health and budget share only for those who may see the budget', async ({
    page,
    browser,
}) => {
    test.slow();
    const rows = (p: Page) => p.getByTestId('project');
    const row = (p: Page, name: string) => rows(p).filter({ hasText: name });

    await signIn(page, 'p16pa');
    await page.goto('/projects/portfolio');
    await expect(page.getByTestId('portfolio')).toBeVisible();
    await expect(row(page, 'Portfolio red')).toContainText('Preko budžeta');
    await expect(row(page, 'Portfolio red')).toContainText(/150\s%/);
    await expect(row(page, 'Portfolio amber')).toContainText(
        'Budžet skoro potrošen',
    );
    await expect(row(page, 'Portfolio amber')).toContainText(/95\s%/);
    await expect(row(page, 'Portfolio green')).toContainText('Dobro');
    await expect(row(page, 'Portfolio green')).toContainText(/10\s%/);
    // 90 minutes booked on the red one.
    await expect(row(page, 'Portfolio red')).toContainText('1:30');

    // Highest share first: red, amber, green.
    await page.getByTestId('sort-budget_used').click();
    await expect(page).toHaveURL(
        /sort=budget_used&dir=asc|dir=asc&sort=budget_used/,
    );
    await page.getByTestId('sort-budget_used').click();
    await expect(page).toHaveURL(/dir=desc/);
    const order = async () => {
        const names = await rows(page).allInnerTexts();
        return ['red', 'amber', 'green'].map((s) =>
            names.findIndex((n) => n.includes(`Portfolio ${s}`)),
        );
    };
    const [red, amber, green] = await order();
    expect(red).toBeGreaterThanOrEqual(0);
    expect(red).toBeLessThan(amber);
    expect(amber).toBeLessThan(green);

    // Grouped by client, with the totals of the group.
    await page.getByTestId('group-customer').click();
    await expect(page.getByTestId('group').first()).toContainText(
        'E2E Customer GmbH',
    );
    await expect(page.getByTestId('sum').first()).toContainText('Ukupno');

    // A viewer sees the same projects and hours, but nothing that comes from the
    // budget (BL-124): no health, no share, column or sort of the share.
    const viewer = await other(browser, 'p16pv');
    await viewer.goto('/projects/portfolio');
    await expect(row(viewer, 'Portfolio red')).toBeVisible();
    await expect(viewer.getByTestId('portfolio')).not.toContainText(
        'Preko budžeta',
    );
    await expect(viewer.getByTestId('portfolio')).not.toContainText(
        'Budžet skoro potrošen',
    );
    await expect(row(viewer, 'Portfolio red')).toContainText('1:30');
    await expect(viewer.getByTestId('sort-booked')).toBeVisible();
    await expect(viewer.getByTestId('sort-budget_used')).toHaveCount(0);
    await expect(viewer.getByTestId('sort-health')).toHaveCount(0);
    await expect(viewer.getByTestId('portfolio')).not.toContainText('%');
    await expect(
        viewer.getByRole('columnheader', { name: 'Potrošen budžet' }),
    ).toHaveCount(0);
    // Asking for the sort by hand gives away nothing either: the share is still not shown.
    await viewer.goto('/projects/portfolio?sort=budget_used&dir=desc');
    await expect(row(viewer, 'Portfolio red')).toBeVisible();
    await expect(viewer.getByTestId('portfolio')).not.toContainText('%');
    await viewer.context().close();
});

// BL-056: who changed which field of a project, the newest first; a field the
// reader may not see is named as restricted.
test('history: who changed which field, newest first, restricted for a viewer', async ({
    page,
    browser,
}) => {
    test.slow();
    const stamp = Date.now().toString(36);
    const renamed = `History renamed ${stamp}`;
    await signIn(page, 'p16ha');
    const id = await startProject(page, `History page ${stamp}`);

    const edit = async (values: Record<string, string>) => {
        await page.getByTestId('edit-project').click();
        const dialog = page.getByRole('dialog');
        for (const [name, value] of Object.entries(values)) {
            await dialog.locator(`[name="${name}"]`).fill(value);
        }
        await page.getByTestId('dialog-save').click();
        await expect(dialog).toBeHidden();
    };
    await edit({ name: renamed });
    await edit({ budget_minor: '123,45' });

    await page.getByTestId('history').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}\/history$/i);
    const entries = page.getByTestId('history-entries').locator('tbody tr');
    await expect(entries).toHaveCount(3);
    // Newest first: the amount, then the name, then the creation. Each by the person who did it.
    await expect(entries.nth(0)).toContainText('Promijenjeno');
    await expect(entries.nth(0)).toContainText('Budžet (iznos)');
    await expect(entries.nth(1)).toContainText('Promijenjeno');
    await expect(entries.nth(1)).toContainText('Naziv');
    await expect(entries.nth(2)).toContainText('Kreirano');
    for (const at of [0, 1, 2]) {
        await expect(entries.nth(at)).toContainText('E2E p16ha');
    }
    // The log keeps the names of the fields, never the values.
    await expect(page.getByTestId('history-entries')).not.toContainText(
        '123,45',
    );

    // A viewer reads the same history; the amount is only "a restricted field".
    const viewer = await other(browser, 'p16hv');
    await viewer.goto(`/projects/${id}/history`);
    const seen = viewer.getByTestId('history-entries').locator('tbody tr');
    await expect(seen).toHaveCount(3);
    await expect(seen.nth(1)).toContainText('Naziv');
    await expect(seen.nth(0)).toContainText('Ograničeno polje');
    await expect(viewer.getByTestId('history-entries')).not.toContainText(
        'Budžet (iznos)',
    );
    await viewer.context().close();
});

test.describe('tablet upright', () => {
    test.use({ viewport: { width: 768, height: 1024 } });

    // The task beside the list: set in the panel, shown in the row; quick add from one line.
    test('task panel: the list row follows the panel, quick add makes a task', async ({
        page,
        browser,
    }) => {
        test.slow();
        const stamp = Date.now().toString(36);
        const quick = `Quick one ${stamp}`;
        await signIn(page, 'p16ta');
        const id = await startProject(page, `Panel page ${stamp}`);
        await page.goto(`/tasks?project=${id}`);

        // An empty line adds nothing; a line with a title makes a task and empties itself.
        const line = page.locator('[name="quick_title"]');
        const add = page.getByTestId('quick-add').getByRole('button');
        await expect(line).toBeVisible();
        await expect(add).toBeDisabled();
        await line.fill('   ');
        await expect(add).toBeDisabled();
        await line.fill(quick);
        await line.press('Enter');
        const row = page.getByTestId('task-row').filter({ hasText: quick });
        await expect(row).toBeVisible();
        await expect(line).toHaveValue('');
        await expect(page.getByTestId('task-row')).toHaveCount(1);

        // The panel sets assignee, priority and due date; the row beside it shows them.
        await row.getByRole('link', { name: quick }).click();
        const panel = page.getByTestId('task-panel');
        await expect(panel).toBeVisible();
        const assignee = panel.locator('[name="assignee"]');
        const done = page.waitForResponse(
            (r) =>
                r.request().method() === 'PATCH' &&
                (r.request().postData() ?? '').includes('assignee_id'),
        );
        await assignee.selectOption({ index: 1 });
        await done;
        const who = (
            await assignee.locator('option:checked').innerText()
        ).trim();
        expect(who).not.toBe('Niko');
        await panel.locator('[name="priority"]').selectOption('high');
        const date = panel.locator('[name="due_date"]');
        await date.fill('2027-03-15');
        await date.press('Enter');
        const shown = async () => {
            await expect(row).toContainText('Visok');
            await expect(row).toContainText(who);
            await expect(row).toContainText(/15\D+0?3\D+2027/);
        };
        await shown();
        await expect(panel).toBeInViewport();
        expect(await overflow(page)).toBe(0);

        // Turned sideways, after a new visit: the same values stand in the list and in the panel.
        const sideways = await browser.newContext({
            viewport: { width: 1024, height: 768 },
            storageState: await page.context().storageState(),
        });
        const turned = await sideways.newPage();
        await turned.goto(`/tasks?project=${id}`);
        const again = turned.getByTestId('task-row').filter({ hasText: quick });
        await expect(again).toContainText('Visok');
        await expect(again).toContainText(who);
        await expect(again).toContainText(/15\D+0?3\D+2027/);
        await again.getByRole('link', { name: quick }).click();
        const beside = turned.getByTestId('task-panel');
        await expect(beside.locator('[name="priority"]')).toHaveValue('high');
        await expect(beside.locator('[name="due_date"]')).toHaveValue(
            '15.03.2027',
        );
        await expect(beside).toBeInViewport();
        expect(await overflow(turned)).toBe(0);
        await sideways.close();

        // A viewer reads the task in the panel, without a field to change and without the quick line.
        const viewer = await other(browser, 'p16tv');
        await viewer.goto(`/tasks?project=${id}`);
        const theirs = viewer
            .getByTestId('task-row')
            .filter({ hasText: quick });
        await expect(theirs).toContainText('Visok');
        await expect(viewer.getByTestId('quick-add')).toHaveCount(0);
        await theirs.getByRole('link', { name: quick }).click();
        await expect(viewer.getByTestId('task-panel')).toContainText(quick);
        await expect(
            viewer.getByTestId('task-panel').locator('[name="priority"]'),
        ).toHaveCount(0);
        await expect(
            viewer.getByTestId('task-panel').locator('[name="due_date"]'),
        ).toHaveCount(0);
        await expect(
            viewer.getByTestId('task-panel').locator('[name="assignee"]'),
        ).toHaveCount(0);
        await viewer.context().close();
    });

    // The team calendar over three months: an absence of next month is not in the first one.
    test('team calendar: three months show the absence on its day', async ({
        page,
        browser,
    }) => {
        test.slow();
        // The day the seeder gave the vacation (first Wednesday of the month after the seeding), read from the database.
        const wednesday = seededVacationDay();
        const day = new Date(`${wednesday}T00:00:00Z`);
        // The first of the three months is the one before it.
        const month = new Date(
            Date.UTC(day.getUTCFullYear(), day.getUTCMonth() - 1, 1),
        )
            .toISOString()
            .slice(0, 7);
        const iso = (d: Date) => d.toISOString().slice(0, 10);
        const near = (by: number) =>
            iso(new Date(day.getTime() + by * 86_400_000));

        await signIn(page, 'p16ca');
        await page.goto(`/absences/team?month=${month}`);
        const person = (p: Page, name: string) =>
            p.getByRole('row').filter({
                // The hours of the month stand behind the name.
                has: p.getByRole('rowheader', {
                    name: new RegExp(`^${name}(\\s|$)`),
                }),
            });
        const mine = person(page, 'E2E p16ca');
        await expect(mine).toBeVisible();
        await expect(mine.locator('[data-test^="absence-"]')).toHaveCount(0);

        // Three months: three month headings, and the day on its column.
        await page.getByTestId('team-view-quarter').click();
        await expect(page).toHaveURL(/view=quarter/);
        await expect(page.locator('th[scope="colgroup"]')).toHaveCount(3);
        const cell = mine.locator(`[data-test$="-${wednesday}"]`);
        await cell.scrollIntoViewIfNeeded();
        await expect(cell).toBeInViewport();
        await expect(cell).toContainText('Godišnji odmor');
        await expect(mine.locator('[data-test^="absence-"]')).toHaveCount(1);
        await expect(mine.locator(`[data-test$="-${near(-1)}"]`)).toHaveCount(
            0,
        );
        await expect(mine.locator(`[data-test$="-${near(1)}"]`)).toHaveCount(0);
        // The cell stands under the heading of its own day.
        const [column, heading] = await cell.evaluate((button) => {
            const td = button.closest('td')!;
            const at = [...td.parentElement!.children].indexOf(td);
            const head = document.querySelectorAll('thead th[scope="col"]')[at];

            return [
                at,
                head?.querySelector('[aria-hidden]')?.textContent?.trim() ?? '',
            ] as const;
        });
        expect(column).toBeGreaterThan(0);
        expect(heading).toBe(String(Number(wednesday.slice(8))));
        expect(await overflow(page)).toBe(0);

        // Held sideways, in a new visit: the same day.
        const sideways = await browser.newContext({
            viewport: { width: 1024, height: 768 },
            storageState: await page.context().storageState(),
        });
        const turned = await sideways.newPage();
        await turned.goto(`/absences/team?month=${month}&view=quarter`);
        const there = person(turned, 'E2E p16ca').locator(
            `[data-test$="-${wednesday}"]`,
        );
        await there.scrollIntoViewIfNeeded();
        await expect(there).toBeInViewport();
        await expect(there).toContainText('Godišnji odmor');
        expect(await overflow(turned)).toBe(0);
        await sideways.close();

        // A viewer sees themselves and nobody else: no row, no absence of the colleague.
        const viewer = await other(browser, 'p16cv');
        await viewer.goto(`/absences/team?month=${month}&view=quarter`);
        await expect(person(viewer, 'E2E p16cv')).toBeVisible();
        await expect(
            viewer.locator('tbody').getByRole('rowheader'),
        ).toHaveCount(1);
        await expect(person(viewer, 'E2E p16ca')).toHaveCount(0);
        await expect(viewer.locator('[data-test^="absence-"]')).toHaveCount(0);
        await viewer.context().close();
    });
});

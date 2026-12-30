/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { lowControls, RECOVERY_CODES, sideways, signIn } from './support';
import type { TestUser } from './support';

// Pages of release 0.29 on a tablet: leave by the hour and what a new working time does to it (S-1854), departments
// (S-1855), own Word templates (S-1850) and looks (S-1853), and all of it from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-029';

const field = (page: Page, name: string) =>
    page.getByRole('dialog').locator(`[name="${name}"]`);

/** Nothing reaches past the screen, and the controls of an open window are high enough for a finger. */
async function fits(page: Page, shot: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS}/${shot}.png`, fullPage: true });
    expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);

    if ((await page.getByRole('dialog').count()) > 0) {
        expect
            .soft(await lowControls(page.getByRole('dialog')), shot)
            .toEqual([]);
    }
}

/** A Tuesday some weeks ahead: no holiday of the Federation falls on it for both users in a year of tests. */
function tuesday(weeks: number): string {
    const day = new Date();
    day.setUTCDate(day.getUTCDate() + ((9 - day.getUTCDay()) % 7) + 7 * weeks);

    return day.toISOString().slice(0, 10);
}

/** Two hours off, seen in the balance, the list and the team calendar, and taken back. */
async function leave(page: Page, weeks: number, shot: string): Promise<void> {
    const day = tuesday(weeks);
    await page.goto(`/absences?year=${day.slice(0, 4)}`);
    const left = page.getByTestId('balance-left');
    const before = await left.innerText();
    await page.getByTestId('new-absence').tap();
    await field(page, 'start_date').fill(day);
    await field(page, 'by_hour').check();
    await field(page, 'from_time').fill('09:00');
    await field(page, 'to_time').fill('11:00');
    await fits(page, `hours-${shot}`);
    const asked = page.waitForResponse(
        (r) => r.request().method() === 'POST' && r.url().endsWith('/absences'),
    );
    await page.getByTestId('dialog-save').tap();
    await asked;
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.goto(`/absences?year=${day.slice(0, 4)}`);
    await expect(left).not.toHaveText(before);
    await expect(left).toContainText('2:00');
    const row = page.getByRole('row').filter({ hasText: '09:00-11:00' });
    await expect(row).toContainText('2:00');
    await fits(page, `leave-${shot}`);

    await page.goto(`/absences/team?month=${day.slice(0, 7)}&view=year`);
    await expect(page.locator('h1').first()).toBeVisible();
    await fits(page, `team-year-${shot}`);

    await page.goto(`/absences?year=${day.slice(0, 4)}`);
    await row.getByTestId('cancel').tap();
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(left).toHaveText(before);
}

/** What another working time would do to the vacation of a colleague; nothing is saved. */
async function preview(page: Page, who: TestUser, shot: string): Promise<void> {
    await page.goto('/absences/working-time');
    const person = page.locator('[name="person"]').first();
    await person.selectOption({ label: `E2E ${who}` });
    await expect(page).toHaveURL(/person=/);
    await page.getByTestId('set-working-time').tap();
    await field(page, 'day_1').fill('4:00');
    await expect(page.getByTestId('vacation-after')).toContainText('7:12');
    await fits(page, `preview-${shot}`);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
}

async function departments(page: Page, name: string, shot: string) {
    await page.goto('/admin/departments');
    await page.locator('#confirm-code').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-password-button').tap();
    await page.getByTestId('new-department').tap();
    await field(page, 'name').fill(name);
    const both = page
        .getByRole('dialog')
        .locator('label', { hasText: /^\s*E2E p29(ar)?\b/ });
    await both.nth(0).tap();
    await both.nth(1).tap();
    await fits(page, `department-${shot}`);
    await page.getByTestId('dialog-save').tap();
    // The head may see the utilization of the people, so a change asks once more.
    await page.locator('#confirm-again').fill(RECOVERY_CODES[2]);
    await page.getByTestId('confirm-again-submit').tap();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await page.getByTestId('dialog-save').tap();
    await expect(
        page.getByTestId('department-row').filter({ hasText: name }),
    ).toBeVisible();
    await fits(page, `departments-${shot}`);

    // The same department in the calendar, in the hours and in the list of users, where an action keeps it.
    for (const [url, part] of [
        ['/absences/team', 'team'],
        ['/absences/working-time', 'hours'],
        ['/admin/users', 'users'],
    ]) {
        await page.goto(url);
        await page
            .locator('select[name="department_id"]')
            .selectOption({ label: name });
        await expect(page).toHaveURL(/department_id=/);
        await expect(
            page.locator('tbody tr').filter({ hasText: 'E2E p29' }).first(),
        ).toBeVisible();
        await fits(page, `department-${part}-${shot}`);
    }
    // The roles of the other one, saved as they are; roles ask who it is once more.
    await page.locator('button:has(+ [data-test="more"])').first().tap();
    await page.getByTestId('dialog-save').tap();
    await page.locator('#confirm-again').fill(RECOVERY_CODES[1]);
    await page.getByTestId('confirm-again-submit').tap();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page).toHaveURL(/department_id=/);
}

/** A look for customers under the tab "Customers", saved, and deleted again with the question answered. */
async function looks(page: Page, tab: string, shot: string): Promise<void> {
    await page.goto('/invoices/design');
    await page.getByRole('button', { name: tab, exact: true }).tap();
    await page.getByTestId('look-new').tap();
    const form = page.getByTestId('look-form');
    const name = `Studio ${Date.now().toString(36)}`;
    await form.locator('[name="look_name"]').fill(name);
    await form.locator('[name="look_layout"]').selectOption('modern');
    await fits(page, `look-${shot}`);
    await page.getByTestId('look-save').tap();
    await expect(form).toHaveCount(0);
    const row = page
        .getByTestId('customer-looks')
        .getByRole('listitem')
        .filter({ hasText: name });
    await expect(row).toBeVisible();
    await fits(page, `looks-${shot}`);
    page.once('dialog', (question) => question.accept());
    await row.locator('[data-test^="look-delete-"]').tap();
    await expect(row).toHaveCount(0);
}

test('leave by the hour, departments, Word templates and looks', async ({
    page,
}) => {
    test.slow();
    mkdirSync(SHOTS, { recursive: true });
    await signIn(page, 'p29');
    await leave(page, 3, 'bs');
    await preview(page, 'p29ar', 'bs');
    await departments(page, `Dizajn ${Date.now().toString(36)}`, 'bs');

    // The template of the program, taken as it is, and the sample made from it.
    await page.goto('/service-reports/templates');
    const starter = page.waitForEvent('download');
    await page.getByTestId('template-starter').tap();
    const file = `${SHOTS}/starter.docx`;
    await (await starter).saveAs(file);
    await page.locator('input[type="file"]').setInputFiles(file);
    await page.getByTestId('template-save').tap();
    await expect(page.getByTestId('template-row')).toHaveCount(1);
    await fits(page, 'templates-bs');
    const sample = page.waitForEvent('download');
    await page.getByTestId('template-sample').tap();
    expect((await sample).suggestedFilename()).toMatch(/\.docx$/);
    page.once('dialog', (question) => question.accept());
    await page.getByTestId('template-remove').tap();
    await expect(page.getByTestId('template-row')).toHaveCount(0);

    await looks(page, 'Klijenti', 'bs');
});

test('the same pages from right to left', async ({ page }) => {
    test.slow();
    mkdirSync(SHOTS, { recursive: true });
    await signIn(page, 'p29ar');
    await leave(page, 4, 'ar');
    await preview(page, 'p29', 'ar');
    await departments(page, `تصميم ${Date.now().toString(36)}`, 'ar');
    await page.goto('/service-reports/templates');
    await expect(page.locator('h1').first()).toBeVisible();
    await fits(page, 'templates-ar');
    await looks(page, 'العملاء', 'ar');
});

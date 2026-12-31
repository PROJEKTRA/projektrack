/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { lowControls, sideways, signIn } from './support';
import type { TestUser } from './support';

// Pages of release 0.28 on a tablet: time from the search (S-1847) and on tasks in the week (S-1842), a costing read
// back (S-1849), views of expenses, reports and the team calendar (S-1852), and all of it from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-028';

const field = (page: Page, name: string) =>
    page.getByRole('dialog').locator(`[name="${name}"]`);

/** A project with one package and one task on it; returns the key of the task. */
async function work(page: Page, stamp: string): Promise<string> {
    await page.goto('/projects');
    await page.getByTestId('new-project').tap();
    await field(page, 'name').fill(`Webstranica ${stamp}`);
    await page.getByTestId('dialog-save').tap();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    for (const name of [`Dizajn ${stamp}`, `Izrada ${stamp}`]) {
        await page.getByTestId('new-package').tap();
        await field(page, 'name').fill(name);
        await page.getByTestId('dialog-save').tap();
        await expect(
            page
                .locator('[data-test^="package-row-"]')
                .filter({ hasText: name }),
        ).toBeVisible();
    }

    await page.goto('/tasks');
    await page.locator('[data-test="new-task"]').first().tap();
    const project = field(page, 'project');
    await project.selectOption(
        await project
            .locator('option', { hasText: `Webstranica ${stamp}` })
            .getAttribute('value'),
    );
    await field(page, 'title').fill(`Početna ${stamp}`);
    const pack = field(page, 'work_package_id');
    await pack.selectOption(
        await pack
            .locator('option', { hasText: `Dizajn ${stamp}` })
            .getAttribute('value'),
    );
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.goto('/tasks');
    const row = page
        .getByRole('row')
        .filter({ hasText: `Početna ${stamp}` })
        .first();

    return (await row.innerText()).match(/[A-Z0-9]+-\d+/)![0];
}

/** Nothing reaches past the screen, and the controls of the part named are high enough for a finger. */
async function fits(page: Page, shot: string, part?: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS}/${shot}.png`, fullPage: true });
    expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);

    if (part) {
        expect
            .soft(await lowControls(page.getByTestId(part)), shot)
            .toEqual([]);
    }
}

/** Time from the search and on a task in the week, both taken back again. */
async function time(page: Page, stamp: string, shot: string): Promise<void> {
    const task = await work(page, stamp);
    await page.goto('/dashboard');
    await expect(page.locator('h1').first()).toBeVisible();
    await page.keyboard.press('Control+k');
    await page
        .getByTestId('command-palette-field')
        .fill(`0:30 dizajn ${stamp} poziv`);
    const option = page
        .getByTestId('command-palette-option')
        .filter({ hasText: `Dizajn ${stamp}` })
        .first();
    await expect(option).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/search-${shot}.png` });
    const booked = page.waitForResponse(
        (r) => r.request().method() !== 'GET' && r.url().includes('time'),
    );
    await option.tap();
    expect((await booked).status()).toBeLessThan(400);

    await page.goto('/timesheets');
    await page.getByTestId('add-task').tap();
    await page.locator('[name="task_words"]').fill(`Početna ${stamp}`);
    await page.getByTestId(`take-${task}`).tap();
    await expect(page.getByTestId(`line-${task}`)).toBeVisible();
    const total = page.getByTestId('week-total');
    const before = await total.innerText();
    const cell = page
        .locator(`[data-test^="cell-${task}-"]:not([disabled])`)
        .first();
    await cell.fill('1:15');
    await cell.press('Tab');
    await expect(total).not.toHaveText(before);
    await fits(page, `week-${shot}`);
    // Taken back by the keyboard alone.
    await page.getByTestId('undo').focus();
    await page.keyboard.press('Enter');
    await expect(total).toHaveText(before);
}

/** The lists with filters and saved views. */
async function lists(page: Page, shot: string): Promise<void> {
    for (const [name, url, chosen] of [
        ['expenses', '/expenses/approvals', 'state=waiting&month=last'],
        ['reports', '/service-reports', 'status=draft&month=last'],
        ['team', '/absences/team', 'view=quarter&month=last'],
    ]) {
        await page.goto(`${url}?${chosen}`);
        await expect(page.locator('h1').first()).toBeVisible();
        await fits(
            page,
            `${name}-${shot}`,
            name === 'team' ? undefined : 'choice-filters',
        );
        await page.getByTestId('save-view').tap();
        await field(page, 'name').fill(`${name} ${shot}`);
        await page.getByTestId('dialog-save').tap();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByTestId('saved-views')).toContainText(
            `${name} ${shot}`,
        );
    }
}

/** The price of the first line changed in the sheet, as a spreadsheet would save it. */
function reprice(path: string): void {
    execFileSync('php', [
        '-r',
        'require "vendor/autoload.php"; $b = PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1]); $b->getActiveSheet()->setCellValue("H2", 95.5); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($b))->save($argv[1]);',
        path,
    ]);
}

test('time from the search and on tasks, a costing read back and saved lists', async ({
    page,
}) => {
    test.slow();
    mkdirSync(SHOTS, { recursive: true });
    const stamp = Date.now().toString(36);
    await signIn(page, 'p28');
    await time(page, stamp, 'bs');
    await lists(page, 'bs');

    await page.goto('/quotes');
    await page.getByTestId('new-quote').tap();
    await field(page, 'company_id').selectOption({
        label: 'E2E Customer GmbH',
    });
    await field(page, 'title').fill(`Ponuda ${stamp}`);
    await page.getByTestId('dialog-save').tap();
    await page.getByTestId('edit-quote').tap();
    while ((await page.locator('[name="lines.0.quantity"]').count()) === 0) {
        await page.getByTestId('add-line').first().tap();
    }
    await page.locator('[name="lines.0.description"]').fill('Dizajn');
    await page.locator('[name="lines.0.quantity"]').fill('2');
    await page.locator('[name="lines.0.unit_price"]').fill('100');
    await page.getByTestId('save-quote').tap();
    await expect(page.getByTestId('quote-editor')).toHaveCount(0);
    await expect(page.getByTestId('quote-totals')).toContainText('200,00');

    const waiting = page.waitForEvent('download');
    await page.locator('a[href*="/costing"]').first().tap();
    const file = `${SHOTS}/costing.xlsx`;
    await (await waiting).saveAs(file);
    reprice(file);
    await page.getByTestId('read-costing').tap();
    await page
        .getByRole('dialog')
        .locator('input[type="file"]')
        .setInputFiles(file);
    // Shown first, saved only then.
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByTestId('costing-change-1')).toContainText('95,50');
    await fits(page, 'costing-bs');
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByTestId('quote-totals')).toContainText('191,00');
});

test('the same pages from right to left', async ({ page }) => {
    test.slow();
    mkdirSync(SHOTS, { recursive: true });
    const stamp = Date.now().toString(36);
    await signIn(page, 'p28ar' satisfies TestUser);
    await time(page, stamp, 'ar');
    await lists(page, 'ar');
});

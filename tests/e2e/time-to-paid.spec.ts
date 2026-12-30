/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { confirmWithCode, signIn } from './support';

// The way a company earns its money, in one piece: booked time, approved by somebody else, on an invoice, issued, paid.
test('time of one person becomes a paid invoice of another', async ({
    page,
    browser,
}) => {
    test.setTimeout(300_000);
    const name = 'Vrijeme do uplate';
    await signIn(page, 'worker');
    const dialog = page.getByRole('dialog');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    await dialog.locator('[name="name"]').fill(name);
    await dialog
        .locator('[name="company_id"]')
        .selectOption({ label: 'E2E Customer GmbH' });
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('new-package').click();
    await dialog.locator('[name="name"]').fill('Izvedba');
    await page.getByTestId('dialog-save').click();
    await expect(
        page
            .locator('[data-test^="package-row-"]')
            .filter({ hasText: 'Izvedba' }),
    ).toBeVisible();

    await page.goto('/timesheets?date=2026-11-11');
    const cell = page
        .getByRole('row')
        .filter({ hasText: name })
        .getByTestId('cell-1-2026-11-11');
    await cell.fill('2');
    await cell.press('Tab');
    await expect(page.getByTestId('week-total')).toHaveText('2:00');
    await page.getByTestId('submit-week').click();
    // The page keeps saying that somebody else has to act now.
    await expect(page.getByTestId('week-waits')).toContainText('2:00');

    const other = await (await browser.newContext()).newPage();
    await signIn(other, 'approver');
    const theirs = other.getByRole('dialog');
    const save = other.getByTestId('dialog-save');

    // An amount as people here write it, with a point between the thousands.
    await other.goto('/rates');
    await other.getByTestId('new-rate').first().click();
    await theirs.locator('[name="scope"]').selectOption('project');
    await theirs.locator('[name="scope_id"]').selectOption({ label: name });
    await theirs.locator('[name="rate"]').fill('1.250,50');
    await theirs.locator('[name="valid_from"]').fill('2026-01-01');
    await save.click();
    await expect(theirs).toBeHidden();
    await expect(
        other.getByRole('row').filter({ hasText: name }).first(),
    ).toContainText('1.250,50');

    await other.goto('/timesheets/approvals');
    await other
        .getByRole('row')
        .filter({ hasText: name })
        .getByRole('checkbox')
        .check();
    await other.getByTestId('approve').click();
    await expect(other.getByRole('row').filter({ hasText: name })).toHaveCount(
        0,
    );
    await page.reload();
    await expect(page.getByTestId('week-waits')).toHaveCount(0);
    await expect(page.getByTestId('approved-by')).toContainText('approver');

    await other.goto('/invoices');
    await other.getByTestId('new-invoice').click();
    await other.getByTestId('kind-time').click();
    await theirs
        .locator('[name="project_id"]')
        .selectOption({ label: await optionWith(other, name) });
    await theirs.locator('[name="period_from"]').fill('2026-11-01');
    await theirs.locator('[name="period_to"]').fill('2026-11-30');
    await save.click();
    // 2 hours of 1,250.50 are 2,501.00, and 17 % VAT.
    await expect(other.getByTestId('gross')).toContainText('2.926,17');

    await other.getByTestId('draft-fiscal').click();
    await theirs.locator('[name="fiscal_reference"]').fill('BF-E2E-VRIJEME');
    await save.click();
    await other.getByTestId('finalize').click();
    await confirmWithCode(other, 'approver');
    await other.getByTestId('finalize').click();
    await save.click();
    await expect(
        other.getByRole('heading', { level: 1, name: /INV-20/ }),
    ).toBeVisible();

    await other.getByTestId('pay').click();
    await expect(theirs.locator('[name="amount"]')).toHaveValue('2926,17');
    await theirs.locator('[name="amount"]').fill('1.000');
    await save.click();
    await expect(theirs).toBeHidden();
    await other.getByTestId('pay').click();
    await expect(theirs.locator('[name="amount"]')).toHaveValue('1926,17');
    await save.click();
    await expect(
        other.getByText('Plaćena', { exact: true }).first(),
    ).toBeVisible();
    await other.context().close();
});

/** The text of the choice that names the project, whatever stands beside the name. */
async function optionWith(page: Page, name: string): Promise<string> {
    const option = page.locator('option').filter({ hasText: name }).first();
    await expect(option).toBeAttached();

    return (await option.textContent())!.trim();
}

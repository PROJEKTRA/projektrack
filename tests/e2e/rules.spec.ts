/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, RECOVERY_CODES, sideways, signIn } from './support';
import type { TestUser } from './support';

// A rule for big quotes on a tablet (S-1885), tried with typed facts (S-2015), run as a service account (S-2006),
// and the log of what all rules did (S-2013); the same from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-033';
const MODULES = ['automation', 'automation_pro'];
test.beforeEach(() => business(true, MODULES));
test.afterEach(() => business(false, MODULES));

async function fits(page: Page, shot: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS}/${shot}.png`, fullPage: true });
    expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);
}

async function confirm(page: Page, code: string): Promise<void> {
    await page.locator('#confirm-again').fill(code);
    await page.getByTestId('confirm-again-submit').tap();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
}

for (const who of ['p33', 'p33ar'] as TestUser[]) {
    test(`a rule for big quotes that runs as a service account (${who})`, async ({
        page,
    }) => {
        test.slow();
        const field = (name: string) => page.locator(`[name="${name}"]`);
        await signIn(page, who);

        await page.goto('/automation/new');
        await field('name').fill(`Big quote ${who}`);
        await field('trigger').selectOption('quotes.sent');
        await page.getByTestId('add-condition').tap();
        await field('conditions.0.field').selectOption('net');
        await field('conditions.0.op').selectOption('min');
        await field('conditions.0.value').fill('5000');
        await page.getByTestId('add-step').tap();
        await field('steps.0.do').selectOption('automation.notify');
        await page
            .getByTestId('step')
            .locator('input[type="checkbox"]')
            .first()
            .check();
        await field('steps.0.settings.text').fill('{{quote.number}}');
        // 4,999 is not enough, and the page says which condition stopped it.
        await field('data.net').fill('4999');
        await field('values.quote.number').fill('Q-7');
        await page.getByTestId('try-rule').tap();
        await expect(page.getByTestId('tried-condition')).toHaveCount(1);
        await expect(page.getByTestId('tried-condition')).toContainText(
            /4.?999/,
        );
        await fits(page, `rule-${who}`);
        await page.getByTestId('save-rule').tap();
        await page.waitForURL(/automation\/[0-9a-z]{26}/);
        const rule = page.url();

        // The first question is a page of its own, the next one comes over the form.
        const make = async () => {
            await field('name').first().fill(`Desk ${who}`);
            await field('roles').first().check();
            await page.getByTestId('save-account').tap();
        };
        await page.goto('/automation/accounts');
        await make();
        await page.locator('#confirm-code').fill(RECOVERY_CODES[0]);
        await page.getByTestId('confirm-password-button').tap();
        await page.waitForURL('**/automation/accounts');
        await make();
        await expect(
            page.locator('li').filter({ hasText: `Desk ${who}` }),
        ).toBeVisible();
        await fits(page, `accounts-${who}`);

        await page.goto(rule);
        await field('runs_as').selectOption({ label: `Desk ${who}` });
        await page.getByTestId('runs-as').tap();
        await confirm(page, RECOVERY_CODES[1]);
        const lent = page.waitForResponse(
            (r) =>
                r.request().method() === 'PUT' && r.url().endsWith('/runs-as'),
        );
        await page.getByTestId('runs-as').tap();
        await lent;
        await page.goto(rule);
        await expect(field('runs_as').locator('option:checked')).toHaveText(
            `Desk ${who}`,
        );
        await page.setViewportSize({ width: 1024, height: 768 });
        await fits(page, `runs-as-${who}`);
        await page.setViewportSize({ width: 768, height: 1024 });

        await page.goto('/automation');
        await page.getByTestId('what-rules-did').tap();
        await expect(page.getByTestId('run-filters')).toBeVisible();
        await fits(page, `log-${who}`);
    });
}

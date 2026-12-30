/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { createServer } from 'node:http';
import type { Server } from 'node:http';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, sideways, signIn } from './support';

// The first day of the service desk with its sample (S-1988), and a draft of a reply on it, which only a person sends
// (S-2004). AI also proposes how to sort it, and a person takes, changes and undoes that (S-1913). A small server here
// answers in place of a model.
test.use({ viewport: { width: 768, height: 1024 }, actionTimeout: 60_000 });

const SHOTS = 'test-results/zz-desk-start';
const DRAFT = 'Dobar dan, nova kaseta stiže sutra.';
const SORTED = JSON.stringify({
    kind: null,
    queue: 'q1',
    reason: 'Štampač stoji, a klijent ne može raditi.',
});
let model: Server;

test.beforeAll(async () => {
    mkdirSync(SHOTS, { recursive: true });
    business(true, ['servicedesk', 'ai']);
    model = createServer((request, response) => {
        let asked = '';
        request.on('data', (part) => (asked += String(part)));
        request.on('end', () => {
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    choices: [
                        {
                            finish_reason: 'stop',
                            message: {
                                content: asked.includes('Sort the request')
                                    ? SORTED
                                    : DRAFT,
                            },
                        },
                    ],
                    usage: { prompt_tokens: 1, completion_tokens: 1 },
                }),
            );
        });
    });
    await new Promise<void>((done) => model.listen(8129, '127.0.0.1', done));
});
test.afterAll(() => {
    model.close();
    business(false, ['servicedesk', 'ai']);
});

async function fits(page: Page, shot: string): Promise<void> {
    for (const [width, height] of [
        [768, 1024],
        [1024, 768],
    ]) {
        await page.setViewportSize({ width, height });
        await page.screenshot({
            path: `${SHOTS}/${shot}-${width}.png`,
            fullPage: true,
        });
        expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);
    }
}

test('the first day leads to a sample, and AI drafts a reply that a person sends', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'deskstart');
    await page.goto('/service-desk');
    await expect(page.getByTestId('desk-start')).toBeVisible();
    await page.getByTestId('add-sample').click();
    await expect(page.getByTestId('remove-sample')).toBeVisible();
    await fits(page, 'start');

    await page.getByRole('button', { name: 'Dodaj red' }).click();
    await page.locator('[name="name"]').fill('E2E Red');
    await page.getByRole('dialog').locator('button[type="submit"]').click();
    await expect(page.getByTestId('queues')).toContainText('E2E Red');

    await page.goto('/service-desk?queue=unplaced');
    const row = page.getByTestId('request-row').first();
    await fits(page, 'sample-list');
    await row.getByRole('link').first().click();

    // Kind, queue and priority: nothing is set before a person takes it.
    await fits(page, 'sort-ask');
    await page.getByTestId('sort-ask').click();
    await expect(page.getByTestId('sort-queue')).toHaveText('E2E Red');
    await expect(page.getByTestId('sort-reason')).toContainText('Štampač');
    await fits(page, 'sort-proposed');
    await page.getByTestId('sort-accept').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('sort-undo')).toBeVisible();
    await expect(page.getByTestId('history')).toContainText('E2E Red');
    await page.getByTestId('sort-change').click();
    await fits(page, 'sort-change');
    await page.getByTestId('sort-form').getByText('Odustani').click();
    await page.getByTestId('sort-undo').click();
    await expect(page.getByTestId('sort-ask')).toBeVisible();

    await page.getByTestId('reply').click();
    const reply = page.locator('[name="reply"]');
    const messages = await page.getByTestId('message').count();

    // By the keyboard: say what to say, and the empty field gets the draft.
    await page.locator('[name="say"]').fill('nova kaseta sutra');
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('ask-draft')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(reply).toHaveValue(DRAFT);
    await fits(page, 'draft');
    await expect(page.getByTestId('message')).toHaveCount(messages);

    // Own words stay, the draft stands below.
    await reply.fill('Moje riječi');
    await page.getByTestId('ask-draft').click();
    await expect(page.getByTestId('draft-below')).toHaveText(DRAFT);
    await expect(reply).toHaveValue('Moje riječi');
    await fits(page, 'draft-below');
    await page.getByTestId('send-reply').click();
    await expect(page.getByTestId('message')).toHaveCount(messages + 1);
    await expect(page.getByTestId('message').last()).toContainText(
        'Moje riječi',
    );

    // From right to left.
    const request = page.url();
    await page.goto('/settings/profile');
    await page.locator('select[name="locale"]').selectOption('ar');
    await page.getByTestId('update-profile-button').click();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await page.goto(request);
    await page.getByTestId('sort-ask').click();
    await expect(page.getByTestId('sort-accept')).toBeVisible();
    await fits(page, 'rtl-sort');
    await page.getByTestId('reply').click();
    await page.locator('[name="say"]').fill('nova kaseta sutra');
    await page.getByTestId('ask-draft').click();
    await expect(reply).toHaveValue(DRAFT);
    await fits(page, 'rtl-draft');

    await page.goto('/service-desk');
    await expect(page.getByTestId('desk-start')).toBeVisible();
    await fits(page, 'rtl-start');
    page.on('dialog', (dialog) => void dialog.accept());
    await page.getByTestId('remove-sample').click();
    await expect(page.getByTestId('add-sample')).toBeVisible();
});

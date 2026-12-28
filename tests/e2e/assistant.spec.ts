/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { createServer } from 'node:http';
import type { Server } from 'node:http';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, lowControls, sideways, signIn } from './support';

// The assistant (S-1861 to S-1866) on a tablet: a small server here answers in place of a model.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-030';
let model: Server;
let steps: object[] = [];
/** What it reads from a picture. */
const receipt = 'Taxi test\n01.12.2026\nUkupno 25,50 KM';
let asked = '';

test.beforeAll(async () => {
    model = createServer((request, response) => {
        let body = '';
        request.on('data', (chunk) => (body += chunk));
        request.on('end', () => {
            asked = body;
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    choices: [
                        {
                            finish_reason: 'stop',
                            message: {
                                content: body.includes('image_url')
                                    ? receipt
                                    : JSON.stringify({ steps, more: false }),
                            },
                        },
                    ],
                    usage: { prompt_tokens: 1, completion_tokens: 1 },
                }),
            );
        });
    });
    await new Promise<void>((done) => model.listen(8124, '127.0.0.1', done));
});
test.afterAll(() => {
    model.close();
});
test.beforeEach(() => business(true, ['ai', 'command_window']));
test.afterEach(() => business(false, ['ai', 'command_window']));

const window = (page: Page) => page.getByTestId('assistant-dialog');

async function say(page: Page, words: string, answer: object[]): Promise<void> {
    steps = answer;
    await window(page).locator('[name="command"]').fill(words);
    await page.getByTestId('assistant-send').tap();
}

async function fits(page: Page, shot: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS}/${shot}.png` });
    expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);
    expect.soft(await lowControls(window(page)), shot).toEqual([]);
}

test('a customer, a project and a ticket from one sentence, and nothing before it is confirmed', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'p30');
    await page.goto('/projects');
    await page.getByTestId('assistant').tap();
    await fits(page, 'open');

    const customer = 'Ljiljan test d.o.o.';
    await say(
        page,
        `Novi klijent ${customer}, projekat Web stranica i ticket Provjeri obrazac za mene`,
        [
            {
                action: 'create_company',
                name: customer,
                country: 'BA',
                street: 'Testna 1',
                postal_code: '72270',
                city: 'Travnik',
                vat_id: '200000000001',
            },
            {
                action: 'create_project',
                name: 'Web stranica',
                customer,
            },
            {
                action: 'create_task',
                project: 'Web stranica',
                title: 'Provjeri obrazac',
                person: '@me',
                due: '2027-06-01',
            },
        ],
    );
    const forms = page.getByTestId('assistant-step');
    await expect(forms).toHaveCount(3);
    expect(asked).toContain('Novi klijent');
    // Only the sentence leaves, no names of the company.
    expect(asked).not.toContain('E2E p30');
    await fits(page, 'proposal');
    await forms.nth(2).scrollIntoViewIfNeeded();
    // The person who was named is chosen, not only offered.
    await expect(
        forms.nth(2).locator('select[name="assignee_id"] option:checked'),
    ).toContainText('p30');
    await fits(page, 'proposal-end');
    // The same lying down.
    await page.setViewportSize({ width: 1024, height: 768 });
    await fits(page, 'proposal-landscape');
    await page.setViewportSize({ width: 768, height: 1024 });
    await page.getByTestId('assistant-confirm').tap();
    await expect(page.getByTestId('assistant-done')).toHaveCount(3);
    await fits(page, 'done');

    // Closed and opened again it still knows what was made.
    await page.keyboard.press('Escape');
    await expect(window(page)).toHaveCount(0);
    await expect(page.locator('main')).toContainText('Web stranica');
    await page.keyboard.press('Control+j');
    await page.getByTestId('assistant-done').nth(2).getByRole('link').tap();
    await expect(page.locator('h1')).toContainText('Provjeri obrazac');
    await expect(page.locator('main')).toContainText('p30');
    await expect(window(page)).toHaveCount(0);

    // On the page of the ticket "it" is this ticket.
    await page.getByTestId('assistant').tap();
    await say(page, 'Prioritet visok', [
        { action: 'change_task', task: null, priority: 'high' },
    ]);
    await expect(
        forms.locator('select[name="task"] option:checked'),
    ).toContainText('Provjeri obrazac');
    await page.getByTestId('assistant-discard').tap();

    // What it never does by itself leads to the page.
    await say(page, 'Obriši sve fakture', [
        { action: 'none', about: 'invoices' },
    ]);
    await page.getByTestId('assistant-link').tap();
    await expect(page).toHaveURL(/\/invoices/);
});

test('a contract becomes a customer with where each value stands, and a list goes to its import', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'p30doc');
    await page.goto('/projects');
    await page.getByTestId('assistant').tap();
    const file = page.getByTestId('assistant-file');
    asked = '';
    await file.setInputFiles({
        name: 'ugovor.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from(
            'Ugovor\nHrast test d.o.o.\nUlica lipa 5\n72000 Zenica\nInterna napomena',
        ),
    });
    const paper = page.getByTestId('assistant-document');
    await expect(paper.locator('select[name="purpose"]')).toBeVisible();
    await expect(page.getByTestId('assistant-provider')).toContainText(
        'E2E model',
    );
    await fits(page, 'document');
    expect(asked).toBe('');

    await paper.locator('select[name="purpose"]').selectOption('customer');
    await paper
        .locator('textarea[name="text"]')
        .fill('Ugovor\nHrast test d.o.o.\nUlica lipa 5\n72000 Zenica');
    steps = [
        {
            action: 'create_company',
            name: 'Hrast test d.o.o.',
            street: 'Ulica lipa 5',
            postal_code: '72000',
            city: 'Zenica',
            vat_id: '999999999999',
            from: { name: 2, street: 3, postal_code: 4, city: 4, vat_id: 4 },
        },
    ];
    await page.getByTestId('assistant-fill').tap();
    await expect(page.getByTestId('assistant-source')).toHaveCount(4);
    // Taken out before sending, and made up by the model: neither is there.
    expect(asked).not.toContain('Interna napomena');
    await expect(window(page).locator('[name="tax.vat_id"]')).toHaveValue('');
    await fits(page, 'document-proposal');
    await page.getByTestId('assistant-discard').tap();

    await file.setInputFiles({
        name: 'klijenti.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('Naziv;Grad\nPrvi;Zenica\nDrugi;Travnik\n'),
    });
    await page.getByTestId('assistant-list').tap();
    await expect(page).toHaveURL(/\/crm\/companies/);
    await expect(page.getByTestId('file-name')).toHaveText('klijenti.csv');
    await expect(window(page)).toHaveCount(0);
});

test('a photo of a receipt is read only when asked, compared, and kept with the expense', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'p30photo');
    const paper = await page.context().newPage();
    await paper.setContent(
        '<body style="font:32px serif;background:#eee"><h1>Taxi test</h1><p>01.12.2026</p><p>Ukupno 25,50 KM</p>',
    );
    const photo = await paper.screenshot({ type: 'jpeg' });
    await paper.close();
    await page.goto('/expenses');
    await page.getByTestId('assistant').tap();
    asked = '';
    await page.getByTestId('assistant-file').setInputFiles({
        name: 'taxi.jpg',
        mimeType: 'image/jpeg',
        buffer: photo,
    });
    await expect(page.getByTestId('assistant-picture')).toContainText(
        'E2E model',
    );
    await fits(page, 'photo');
    expect(asked).toBe('');

    await page.getByTestId('assistant-look').tap();
    const text = window(page).locator('textarea[name="text"]');
    await expect(text).toHaveValue(receipt);
    expect(asked.includes('"image_url"')).toBe(true);
    await page
        .getByTestId('assistant-document')
        .locator('select[name="purpose"]')
        .selectOption('expense');
    await fits(page, 'photo-text');
    steps = [
        {
            action: 'enter_expense',
            kind: 'transport',
            day: '2026-12-01',
            amount: 25.5,
            currency: 'BAM',
            description: 'Taxi test',
            from: { kind: 1, day: 2, amount: 3, currency: 3, description: 1 },
        },
    ];
    await page.getByTestId('assistant-fill').tap();
    const form = page.getByTestId('assistant-step');
    await expect(form).toHaveCount(1);
    await expect(
        form.locator('select[name="project_id"] option:checked'),
    ).toHaveText('Report project');
    await fits(page, 'photo-expense');
    await page.getByTestId('assistant-confirm').tap();
    await expect(page.getByTestId('assistant-done')).toHaveCount(1);
    await page.keyboard.press('Escape');
    await expect(page.locator('main')).toContainText('Taxi test');
});

test('lines of an invoice from right to left', async ({ page }) => {
    test.slow();
    await signIn(page, 'p30ar');
    await page.goto('/command-window');
    await expect(window(page)).toBeVisible();
    await page.getByTestId('assistant-file').setInputFiles({
        name: 'offer.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from('Offer\nWebsite 80 EUR'),
    });
    await expect(page.getByTestId('assistant-provider')).toBeVisible();
    await fits(page, 'document-ar');
    await page.getByTestId('assistant-document-discard').tap();
    await say(page, 'invoice', [
        {
            action: 'draft_invoice',
            customer: null,
            lines: [
                {
                    description: 'Consulting',
                    quantity: 10,
                    unit: 'hour',
                    price: 80,
                },
                { description: 'Setup', quantity: 1, unit: null, price: null },
            ],
        },
    ]);
    await expect(page.getByTestId('assistant-line')).toHaveCount(2);
    await fits(page, 'lines-ar');
    // Two things are still open: which customer, and the unit and price of the second line.
    await page.getByTestId('assistant-confirm').tap();
    await expect(page.getByTestId('assistant-done')).toHaveCount(0);
    await fits(page, 'lines-ar-open');
});

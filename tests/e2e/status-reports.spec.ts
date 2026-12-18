/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { signIn } from './support';

/** Synthetic contact of the customer (E2eSeeder::CONTACT_EMAIL). */
const CONTACT = 'e2e-contact@customer.example.test';

/** Last month in UTC: E2eSeeder books 2:00 approved and 0:45 not approved in it. */
function lastMonth(): { from: string; to: string } {
    const now = new Date();
    const first = new Date(
        Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), 1),
    );
    const from = new Date(
        Date.UTC(first.getUTCFullYear(), first.getUTCMonth() - 1, 1),
    );
    const to = new Date(first.getTime() - 86_400_000);

    return {
        from: from.toISOString().slice(0, 10),
        to: to.toISOString().slice(0, 10),
    };
}

// BL-060: a status report from draft to seal, PDF, mail and new version in a real browser.
// One test, because a code of the authenticator app is accepted only once.
test.setTimeout(180_000);
test('writes, approves, mails and versions a status report', async ({
    page,
    browser,
}, testInfo) => {
    const { from, to } = lastMonth();
    const cards = page.locator('li[data-test^="report-"]');
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);

    await signIn(page, 'status');
    await page.goto('/projects');
    await page.getByRole('link', { name: /Status project/ }).click();
    await page.getByTestId('reports').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}\/status-reports$/i);
    const reportsUrl = page.url();

    // No report yet: the empty state offers the first one.
    await expect(cards).toHaveCount(0);
    await page.getByTestId('new-report').click();

    // A period that ends before it starts is refused and nothing is stored.
    await field('period_from').fill(to);
    await field('period_to').fill(from);
    await field('health').selectOption('amber');
    await field('highlights').fill('Kickoff held');
    await field('risks').fill('Supplier delay');
    await field('next_steps').fill('Order hardware');
    await page.getByTestId('dialog-save').click();
    await expect(dialog).toBeVisible();
    await expect(field('period_to')).toHaveAttribute('aria-invalid', 'true');
    // The message names the field in words, not by its key.
    await expect(dialog.getByText('kraj perioda').first()).toBeVisible();
    await expect(cards).toHaveCount(0);

    // The right period is stored as a draft with its texts.
    await field('period_from').fill(from);
    await field('period_to').fill(to);
    await page.getByTestId('dialog-save').click();
    await expect(dialog).toBeHidden();
    await expect(cards).toHaveCount(1);
    const id = (await cards.first().getAttribute('data-test'))!.slice(
        'report-'.length,
    );
    const card = page.getByTestId(`report-${id}`);
    await expect(page.getByTestId(`status-${id}`)).toHaveText(/Nacrt/);
    await expect(card).toContainText('Budžet skoro potrošen');
    await expect(page.getByTestId(`highlights-${id}`)).toHaveText(
        'Kickoff held',
    );
    await expect(page.getByTestId(`risks-${id}`)).toHaveText('Supplier delay');
    await expect(page.getByTestId(`next_steps-${id}`)).toHaveText(
        'Order hardware',
    );

    // Live figures: the period and to date, and the note about time not approved yet.
    await expect(page.getByTestId(`period-booked-${id}`)).toHaveText('2:45 h');
    await expect(page.getByTestId(`period-approved-${id}`)).toHaveText(
        '2:00 h',
    );
    await expect(page.getByTestId(`figures-${id}`)).toContainText('2:45 h');
    await expect(page.getByTestId(`figures-note-${id}`)).toContainText(
        'Brojke uživo',
    );
    await expect(page.getByTestId(`open-entries-${id}`)).toContainText(
        '1 stavka vremena',
    );

    // A draft has no PDF, no mail and no new version yet.
    await expect(page.getByTestId(`pdf-${id}`)).toHaveCount(0);
    await expect(page.getByTestId(`send-${id}`)).toHaveCount(0);
    await expect(page.getByTestId(`version-${id}`)).toHaveCount(0);

    // Edit: health and text change, the period does not, and AI is off by default.
    await page.getByTestId(`edit-${id}`).click();
    await expect(dialog).toBeVisible();
    await expect(field('period_from')).toHaveCount(0);
    await expect(page.getByTestId('suggest')).toHaveCount(0);
    await field('health').selectOption('red');
    await field('highlights').fill('Kickoff held and plan agreed');
    await page.getByTestId('dialog-save').click();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId(`highlights-${id}`)).toHaveText(
        'Kickoff held and plan agreed',
    );
    await expect(card).toContainText('Preko budžeta');

    // Approve: the question names the time not approved, then the report is sealed.
    let question = '';
    page.once('dialog', (confirm) => {
        question = confirm.message();
        void confirm.accept();
    });
    await page.getByTestId(`approve-${id}`).click();
    await expect(page.getByTestId(`status-${id}`)).toHaveText(/Odobren/);
    expect(question).toContain('1 stavka vremena');
    await expect(page.getByTestId(`edit-${id}`)).toHaveCount(0);
    await expect(page.getByTestId(`delete-${id}`)).toHaveCount(0);
    await expect(page.getByTestId(`approve-${id}`)).toHaveCount(0);
    await expect(page.getByTestId(`figures-note-${id}`)).toContainText(
        'Zapečaćene brojke',
    );
    await expect(page.getByTestId(`period-booked-${id}`)).toHaveText('2:45 h');
    await expect(page.getByTestId(`open-entries-${id}`)).toHaveCount(0);

    // PDF: the file is named after number and period and is a real PDF.
    const pdf = page.getByTestId(`pdf-${id}`);
    await expect(pdf).toBeVisible();
    // One request: the headers of the answer and the bytes of the saved file.
    const download = page.waitForEvent('download');
    const answer = page.waitForResponse((r) => r.url().endsWith(`/${id}/pdf`));
    await pdf.click();
    const file = await download;
    expect(file.suggestedFilename()).toBe(
        `status-report-E2E-2-${from}-${to}.pdf`,
    );
    const response = await answer;
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/pdf');
    expect(response.headers()['cache-control']).toContain('no-store');
    expect(
        readFileSync(await file.path())
            .subarray(0, 5)
            .toString('latin1'),
    ).toBe('%PDF-');

    // Mail: choose the contact of the customer; the queue is sync, the mailer is the array driver.
    await page.getByTestId(`send-${id}`).click();
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('dialog-save')).toBeDisabled();
    await page.getByTestId(`contact-${CONTACT}`).check();
    await expect(page.getByTestId('send-confirm')).toContainText(CONTACT);
    await expect(page.getByTestId('dialog-save')).toBeEnabled();
    await page.getByTestId('dialog-save').click();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId(`mails-sent-${id}`)).toContainText(
        '1 poruka',
    );
    await expect(page.getByTestId(`mails-failed-${id}`)).toHaveCount(0);

    // Whoever writes and approves but may not mail sees the PDF and no mail button.
    const other = await browser.newContext({
        baseURL: testInfo.project.use.baseURL,
        locale: 'en-GB',
        timezoneId: 'UTC',
    });
    const reader = await other.newPage();
    await signIn(reader, 'reader');
    await reader.goto(reportsUrl);
    await expect(reader.getByTestId(`pdf-${id}`)).toBeVisible();
    await expect(reader.getByTestId(`version-${id}`)).toBeVisible();
    await expect(reader.getByTestId(`send-${id}`)).toHaveCount(0);
    await other.close();

    // A new version copies the text into a draft; the sealed one stays and gets no second version.
    await page.getByTestId(`version-${id}`).click();
    await expect(cards).toHaveCount(2);
    await expect(page.getByTestId(`version-${id}`)).toHaveCount(0);
    const next = cards.filter({ hasText: 'Verzija 2' });
    await expect(next).toHaveCount(1);
    const nextId = (await next.getAttribute('data-test'))!.slice(
        'report-'.length,
    );
    await expect(page.getByTestId(`status-${nextId}`)).toHaveText(/Nacrt/);
    await expect(page.getByTestId(`highlights-${nextId}`)).toHaveText(
        'Kickoff held and plan agreed',
    );
    await expect(page.getByTestId(`status-${id}`)).toHaveText(/Odobren/);

    // The new draft can be deleted; the sealed report stays.
    page.once('dialog', (confirm) => void confirm.accept());
    await page.getByTestId(`delete-${nextId}`).click();
    await expect(cards).toHaveCount(1);
    await expect(page.getByTestId(`report-${id}`)).toBeVisible();
    await expect(page.getByTestId(`version-${id}`)).toBeVisible();
});

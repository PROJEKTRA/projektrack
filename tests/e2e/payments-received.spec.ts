/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { confirmWithCode, signIn } from './support';

// S-1728: a payment received is proposed for the invoice it names, booked only when a person confirms, taken back
// and split by hand. Synthetic data only, with a public example IBAN.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

test('a payment received is booked only after the confirmation, taken back and split by hand (S-1728)', async ({
    page,
}) => {
    test.setTimeout(300_000);
    await signIn(page, 'paymentin');
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    const save = page.getByTestId('dialog-save');

    // An issued invoice of 234.00 BAM: 200.00 and 17 % VAT.
    await page.goto('/invoices');
    await page.getByTestId('new-invoice').tap();
    await page.getByTestId('kind-free').tap();
    await field('company_id').selectOption({ label: 'E2E Customer GmbH' });
    await dialog.getByRole('button', { name: 'Dodaj stavku' }).tap();
    await field('lines.0.description').fill('Odrzavanje');
    await field('lines.0.quantity').fill('2');
    await field('lines.0.unit_price').fill('100');
    await save.tap();
    await expect(page.getByTestId('gross')).toContainText('234,00');
    await page.getByTestId('draft-fiscal').tap();
    await field('fiscal_reference').fill('BF-E2E-UPLATA');
    await save.tap();
    await page.getByTestId('finalize').tap();
    await confirmWithCode(page, 'paymentin');
    await page.getByTestId('finalize').tap();
    await save.tap();
    const heading = page.getByRole('heading', { level: 1, name: /INV-20/ });
    await expect(heading).toBeVisible();
    const number = (await heading.innerText()).match(/INV-20\d\d-\d+/)![0];
    const invoice = await page.context().newPage();
    await invoice.goto(page.url());
    const status = (text: string) =>
        expect(invoice.getByText(text, { exact: true }).first()).toBeVisible();
    await status('Otvorena');

    // An account of its own: the other specs count the rows of the seeded one.
    await page.goto('/bank');
    await page.getByTestId('new-account').tap();
    await field('name').fill('E2E uplate');
    await field('currency').fill('BAM');
    await field('iban').fill('DE89 3704 0044 0532 0130 00');
    await save.tap();
    await expect(dialog).toBeHidden();
    const account = page.getByRole('link', { name: 'E2E uplate' });
    const title = page.getByRole('heading', { level: 1, name: 'E2E uplate' });
    await expect(account.or(title).first()).toBeVisible();
    if (await account.isVisible()) {
        await account.tap();
    }
    await expect(title).toBeVisible();

    // Two payments: one names the invoice and pays all of it, the other says nothing.
    const today = new Date()
        .toISOString()
        .slice(0, 10)
        .split('-')
        .reverse()
        .join('.');
    await page.getByTestId('statement-input').setInputFiles({
        name: 'uplate.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            `Datum;Betrag;Zweck;Name\n${today};234,00;Uplata ${number};E2E Customer\n${today};50,00;Akontacija;Neko drugi\n`,
        ),
    });
    const panel = page.getByTestId('csv-panel');
    await panel.locator('[name="reference"]').selectOption('3: Zweck');
    await panel.locator('[name="counterparty"]').selectOption('4: Name');
    await page.getByTestId('csv-go').tap();
    const rows = page.getByTestId('transactions').locator('tbody');
    await expect(rows).toHaveCount(2);
    const full = rows.filter({ hasText: number });
    const part = rows.filter({ hasText: 'Akontacija' });

    // Only the one with the number is proposed, and proposed is not paid.
    await expect(page.getByTestId('proposal')).toHaveCount(1);
    await expect(full.getByTestId('proposal')).toContainText('234,00');
    await invoice.reload();
    await status('Otvorena');

    // On an upright tablet the button is in sight without moving the table sideways (S-1782).
    await page.setViewportSize({ width: 768, height: 1024 });
    const button = full.getByTestId('confirm-match');
    await button.evaluate((e) =>
        e.scrollIntoView({ block: 'center', inline: 'nearest' }),
    );
    expect(
        await button.evaluate((e) => {
            let box = e.parentElement;
            while (box !== null && box.scrollLeft === 0) {
                box = box.parentElement;
            }

            return box === null;
        }),
    ).toBe(true);
    await expect(button).toBeInViewport({ ratio: 1 });
    await page.setViewportSize({ width: 1024, height: 768 });
    await full.getByTestId('confirm-match').tap();
    await expect(full.getByTestId('undo-match')).toBeVisible();
    await expect(full).toContainText('Upareno');
    await invoice.reload();
    await status('Plaćena');

    // Taken back, the invoice is open again and the payment is proposed as before.
    await full.getByTestId('undo-match').tap();
    await expect(full.getByTestId('proposal')).toBeVisible();
    await invoice.reload();
    await status('Otvorena');

    // By hand: more than was paid in is refused in the dialog, the 50.00 pay a part.
    await part.getByTestId('split-open').tap();
    await dialog.getByTestId('split-add').filter({ hasText: number }).tap();
    const amount = dialog.getByTestId('split-row').locator('input');
    await amount.fill('60,00');
    await expect(dialog.getByTestId('split-left')).toHaveClass(
        /text-destructive/,
    );
    await save.tap();
    await expect(dialog).toBeVisible();
    await invoice.reload();
    await status('Otvorena');
    await amount.fill('50,00');
    await expect(dialog.getByTestId('split-left')).toContainText(/\b0,00/);
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(part.getByTestId('undo-match')).toContainText('50,00');
    await invoice.reload();
    await status('Djelimično plaćena');
});

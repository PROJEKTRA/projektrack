/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { crc32, deflateSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import type { Locator, Page, Request, Response } from '@playwright/test';
import { confirmWithCode, RECOVERY_CODES, signIn } from './support';

// S-1703: the live preview of a draft. S-1745: the company's own payment code.

const SHOTS = 'test-results/zz-preview';
const LINE = 'Pregled sistema';
const CHANGED = 'Izmijenjena stavka';

/** An answer of the live preview to input that holds this text; "too many at once" is asked again by the page. */
function previewOf(page: Page, text: string): Promise<Response> {
    // An editor that was just left may still get its last answer: only what is asked from now on counts.
    const asked = new Set<Request>();
    page.on('request', (request) => asked.add(request));

    return page.waitForResponse(
        (r) =>
            asked.has(r.request()) &&
            r.url().endsWith('/draft-preview') &&
            r.request().method() === 'POST' &&
            (r.request().postData() ?? '').includes(text) &&
            r.status() !== 429,
    );
}

async function expectPdf(answer: Promise<Response>): Promise<void> {
    const response = await answer;

    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/pdf');
}

/** What reaches past the screen sideways, or scrolls sideways, in the editor and the page. */
async function sideways(dialog: Locator, width: number): Promise<string[]> {
    return dialog.evaluate((root, screen) => {
        const found: string[] = [];

        if (document.documentElement.scrollWidth > screen) {
            found.push('the page scrolls sideways');
        }

        for (const e of [root, ...root.querySelectorAll('*')]) {
            const r = e.getBoundingClientRect();

            if (!r.width || !r.height || e.closest('.sr-only, svg')) {
                continue;
            }

            const name = `${e.tagName.toLowerCase()} ${e.getAttribute('name') ?? e.getAttribute('data-test') ?? ''}`;

            if (r.left < -1 || r.right > screen + 1) {
                found.push(`${name} reaches past the screen`);
            } else if (
                ['auto', 'scroll'].includes(getComputedStyle(e).overflowX) &&
                e.scrollWidth > e.clientWidth + 1
            ) {
                found.push(`${name} scrolls sideways`);
            }
        }

        return found;
    }, width);
}

/** Buttons, links and fields lower than 40 px; checkboxes are 24 px by design (WCAG 2.2, 2.5.8). */
async function low(dialog: Locator): Promise<string[]> {
    return dialog
        .locator(
            'button, a[href], select, textarea, input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"])',
        )
        .evaluateAll((controls) =>
            controls.flatMap((e) => {
                const { height } = e.getBoundingClientRect();

                return height &&
                    height < 39.5 &&
                    !e.closest('.sr-only, [aria-hidden="true"]')
                    ? [
                          `${e.tagName.toLowerCase()} ${e.getAttribute('name') ?? e.textContent?.trim()} is ${Math.round(height)} px`,
                      ]
                    : [];
            }),
        );
}

test.describe('on a tablet', () => {
    test.use({
        viewport: { width: 1024, height: 768 },
        hasTouch: true,
        isMobile: true,
    });

    test('the preview stands beside the draft editor or is its second step, and saves nothing (S-1703)', async ({
        page,
    }) => {
        test.slow();
        await signIn(page, 'preview');

        // The draft is created in a dialog; its editor is a page of its own.
        const dialog = page.getByRole('dialog');
        const editor = page.getByTestId('draft-editor');
        const field = (name: string) => editor.locator(`[name="${name}"]`);
        const description = field('lines.0.description');
        // The viewer of the browser, or the download where it has none.
        const preview = editor.locator(
            'iframe[title="Pregled"], a[download="draft.pdf"]',
        );
        const steps = editor.getByTestId('dialog-step');
        const lines = page.locator('table tbody');
        const back = () => editor.getByTestId('editor-back').click();
        /** Leaving with something typed is asked first. */
        const drop = async () => {
            page.once('dialog', (question) => void question.dismiss());
            await back();
            await expect(description).toHaveValue(CHANGED);
            page.once('dialog', (question) => void question.accept());
            await back();
        };

        // A draft of its own, discarded at the end: it takes no number.
        await page.goto('/invoices');
        await page.getByTestId('new-invoice').click();
        await page.getByTestId('kind-free').click();
        await dialog.locator('[name="company_id"]').selectOption({
            label: 'E2E Customer GmbH',
        });
        await dialog.getByRole('button', { name: 'Dodaj stavku' }).click();
        await dialog.locator('[name="lines.0.description"]').fill(LINE);
        await dialog.locator('[name="lines.0.quantity"]').fill('1');
        await dialog.locator('[name="lines.0.unit_price"]').fill('100');
        await page.getByTestId('dialog-save').click();
        await page.waitForURL(/\/invoices\/[0-9a-z]{26}$/i);
        await expect(page.getByTestId('gross')).toContainText(/117[.,]00/);

        // Everything that is sent while an editor is open.
        const sent: string[] = [];
        page.on('request', (request) => {
            if (request.method() !== 'GET') {
                sent.push(
                    `${request.method()} ${new URL(request.url()).pathname}`,
                );
            }
        });

        // 1024 x 768: beside the fields.
        const first = previewOf(page, LINE);
        await page.getByTestId('edit-invoice').click();
        await expectPdf(first);
        await expect(steps).toHaveCount(0);

        const changed = previewOf(page, CHANGED);
        await description.fill(CHANGED);
        await expectPdf(changed);
        await expect(preview).toBeVisible();

        const fieldBox = (await description.boundingBox())!;
        const previewBox = (await preview.boundingBox())!;
        expect(previewBox.x).toBeGreaterThanOrEqual(
            fieldBox.x + fieldBox.width,
        );
        expect(await low(editor)).toEqual([]);
        expect(await sideways(editor, 1024)).toEqual([]);
        await page.screenshot({ path: `${SHOTS}/invoice-preview-1024.png` });

        await drop();
        await expect(editor).toHaveCount(0);
        expect(sent.length).toBeGreaterThan(0);
        expect(
            sent.filter((s) => !/^POST .*\/draft-(preview|totals)$/.test(s)),
        ).toEqual([]);
        await page.reload();
        await expect(lines).toContainText(LINE);
        await expect(lines).not.toContainText(CHANGED);

        // 768 x 1024: a second step.
        await page.setViewportSize({ width: 768, height: 1024 });
        sent.length = 0;
        await page.getByTestId('edit-invoice').click();
        await expect(editor).toBeVisible();
        expect(
            await page.evaluate(() => matchMedia('(pointer: coarse)').matches),
        ).toBe(true);
        await expect(steps).toHaveCount(2);
        await expect(steps.nth(0)).toHaveAttribute('aria-pressed', 'true');
        await expect(description).toHaveValue(LINE);
        await expect(preview).toHaveCount(0);
        expect(await low(editor)).toEqual([]);
        expect(await sideways(editor, 768)).toEqual([]);

        await description.fill(CHANGED);
        const second = previewOf(page, CHANGED);
        await steps.nth(1).click();
        await expectPdf(second);
        await expect(steps.nth(1)).toHaveAttribute('aria-pressed', 'true');
        await expect(preview).toBeVisible();
        await expect(description).toBeHidden();
        expect(await low(editor)).toEqual([]);
        expect(await sideways(editor, 768)).toEqual([]);
        await page.screenshot({ path: `${SHOTS}/invoice-preview-768.png` });

        // Back to the fields: what was typed is still there, and leaving drops it.
        await steps.nth(0).click();
        await expect(description).toHaveValue(CHANGED);
        await drop();
        await expect(editor).toHaveCount(0);
        expect(
            sent.filter((s) => !/^POST .*\/draft-(preview|totals)$/.test(s)),
        ).toEqual([]);
        await page.reload();
        await expect(lines).toContainText(LINE);
        await expect(lines).not.toContainText(CHANGED);
        await expect(page.getByTestId('gross')).toContainText(/117[.,]00/);

        // Nothing stays behind for the other specs.
        await page.getByTestId('draft-more').click();
        await page.getByTestId('discard-invoice').click();
        await page.getByTestId('dialog-save').click();
        await page.waitForURL(/\/invoices$/);
    });

    test('the preview stands beside the quote editor or is its second step, and saves nothing (S-1703)', async ({
        page,
    }) => {
        test.slow();
        await signIn(page, 'quotepreview');

        // The editor is a page of its own, as for an invoice draft.
        const editor = page.getByTestId('quote-editor');
        const field = (name: string) => editor.locator(`[name="${name}"]`);
        const description = field('lines.0.description');
        const preview = editor.locator(
            'iframe[title="Pregled"], a[download="draft.pdf"]',
        );
        const steps = editor.getByTestId('dialog-step');
        const lines = page.locator('table tbody');
        const totals = page.getByTestId('quote-totals');
        /** Leaving with something typed is asked first. */
        const drop = async () => {
            page.once('dialog', (question) => void question.dismiss());
            await editor.getByTestId('editor-back').click();
            await expect(description).toHaveValue(CHANGED);
            page.once('dialog', (question) => void question.accept());
            await editor.getByTestId('editor-back').click();
        };

        // A draft of its own, discarded at the end.
        await page.goto('/quotes');
        await page.getByTestId('new-quote').click();
        const create = page.getByRole('dialog');
        await create.locator('[name="company_id"]').selectOption({
            label: 'E2E Customer GmbH',
        });
        await create.locator('[name="title"]').fill('Pregled ponude');
        await page.getByTestId('dialog-save').click();
        await page.waitForURL(/\/quotes\/[0-9a-z]{26}$/i);
        await page.getByTestId('edit-quote').click();
        await editor.getByTestId('add-line').click();
        await description.fill(LINE);
        await field('lines.0.quantity').fill('1');
        await field('lines.0.unit_price').fill('100');
        await editor.getByTestId('save-quote').click();
        await expect(totals).toContainText(/117[.,]00/);

        // Everything that is sent while an editor is open.
        const sent: string[] = [];
        page.on('request', (request) => {
            if (request.method() !== 'GET') {
                sent.push(
                    `${request.method()} ${new URL(request.url()).pathname}`,
                );
            }
        });

        // 1024 x 768: beside the fields.
        const first = previewOf(page, LINE);
        await page.getByTestId('edit-quote').click();
        await expectPdf(first);
        await expect(steps).toHaveCount(0);

        const changed = previewOf(page, CHANGED);
        await field('lines.0.quantity').fill('3');
        await description.fill(CHANGED);
        await expectPdf(changed);
        await expect(preview).toBeVisible();

        const fieldBox = (await description.boundingBox())!;
        const previewBox = (await preview.boundingBox())!;
        expect(previewBox.x).toBeGreaterThanOrEqual(
            fieldBox.x + fieldBox.width,
        );
        expect(await sideways(editor, 1024)).toEqual([]);
        await page.screenshot({ path: `${SHOTS}/quote-preview-1024.png` });

        await drop();
        await expect(editor).toHaveCount(0);
        expect(sent.length).toBeGreaterThan(0);
        expect(sent.filter((s) => !/^POST .*\/draft-preview$/.test(s))).toEqual(
            [],
        );
        await page.reload();
        await expect(lines).toContainText(LINE);
        await expect(lines).not.toContainText(CHANGED);

        // 768 x 1024: a second step.
        await page.setViewportSize({ width: 768, height: 1024 });
        sent.length = 0;
        await page.getByTestId('edit-quote').click();
        await expect(steps).toHaveCount(2);
        await expect(steps.nth(0)).toHaveAttribute('aria-pressed', 'true');
        await expect(description).toHaveValue(LINE);
        await expect(preview).toHaveCount(0);
        expect(await low(editor)).toEqual([]);
        expect(await sideways(editor, 768)).toEqual([]);

        await description.fill(CHANGED);
        const second = previewOf(page, CHANGED);
        await steps.nth(1).click();
        await expectPdf(second);
        await expect(steps.nth(1)).toHaveAttribute('aria-pressed', 'true');
        await expect(preview).toBeVisible();
        await expect(description).toBeHidden();
        expect(await low(editor)).toEqual([]);
        expect(await sideways(editor, 768)).toEqual([]);

        // Back to the fields: what was typed is still there, and closing drops it.
        await steps.nth(0).click();
        await expect(description).toHaveValue(CHANGED);
        await drop();
        await expect(editor).toHaveCount(0);
        expect(sent.filter((s) => !/^POST .*\/draft-preview$/.test(s))).toEqual(
            [],
        );
        await page.reload();
        await expect(lines).toContainText(LINE);
        await expect(lines).not.toContainText(CHANGED);
        await expect(totals).toContainText(/117[.,]00/);

        // Nothing stays behind for the other specs.
        await page.getByRole('button', { name: 'Odbaci', exact: true }).click();
        await page.getByTestId('dialog-save').click();
        await page.waitForURL(/\/quotes$/);
    });
});

/** A synthetic square of black and white blocks as a PNG, 64 x 64 px; it is no payment code. */
function picture(): Buffer {
    const chunk = (type: string, data: Buffer): Buffer => {
        const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
        const out = Buffer.alloc(body.length + 8);
        out.writeUInt32BE(data.length, 0);
        body.copy(out, 4);
        out.writeUInt32BE(crc32(body), body.length + 4);

        return out;
    };
    const header = Buffer.alloc(13);
    header.writeUInt32BE(64, 0);
    header.writeUInt32BE(64, 4);
    header[8] = 8; // bit depth; colour type 0 is grey

    // Each row starts with its filter byte (none).
    const rows = Buffer.alloc(64 * 65);
    for (let y = 0; y < 64; y++) {
        for (let x = 0; x < 64; x++) {
            rows[y * 65 + 1 + x] = ((x >> 3) + (y >> 3)) % 2 ? 255 : 0;
        }
    }

    return Buffer.concat([
        Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
        chunk('IHDR', header),
        chunk('IDAT', deflateSync(rows)),
        chunk('IEND', Buffer.alloc(0)),
    ]);
}

/** Saves the design and waits for the answer, so a reload does not cut it off. */
async function saveDesign(page: Page): Promise<void> {
    const saved = page.waitForResponse(
        (r) => r.request().redirectedFrom()?.method() === 'PUT',
    );
    await page.getByTestId('save-design').click();
    expect((await saved).ok()).toBe(true);
}

test('the own payment code is uploaded, shown and removed again (S-1745)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'qr');
    await page.goto('/invoices/design');
    await confirmWithCode(page, 'qr');
    await page.waitForURL('**/invoices/design');

    const choice = page.locator('[name="payment_qr"]');
    const own = page.getByTestId('qr-own');
    const current = page.getByTestId('qr-current');

    await expect(choice).toHaveValue('');
    await expect(own).toHaveCount(0);
    // The choice sends a live preview: the upload below is pressed while the server still draws it,
    // and its question must not get lost with the session the preview holds (S-1703, S-1712).
    const preview = page.waitForRequest(
        (r) => r.url().endsWith('/design-sample') && r.method() === 'POST',
    );
    await choice.selectOption('own');
    await expect(own).toBeVisible();
    await expect(current).toHaveCount(0);

    await own.locator('input[type="file"]').setInputFiles({
        name: 'synthetic-code.png',
        mimeType: 'image/png',
        buffer: picture(),
    });
    await preview;
    await page.getByTestId('qr-upload').click();
    // Where money goes is asked every time (S-1712): a recovery code, then the button again.
    await page.locator('#confirm-again').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await page.getByTestId('qr-upload').click();
    await expect(current).toBeVisible();
    await expect(current).toHaveAttribute('src', /^data:image\/png;base64,/);
    // The browser can read what the server stored.
    await expect
        .poll(() =>
            current.evaluate((img) => (img as HTMLImageElement).naturalWidth),
        )
        .toBe(64);

    // Saving the design keeps the picture, which its form does not carry.
    await saveDesign(page);
    await page.reload();
    await expect(choice).toHaveValue('own');
    await expect(current).toBeVisible();
    await current.scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${SHOTS}/payment-qr.png` });

    await page.getByTestId('qr-remove').click();
    await expect(current).toHaveCount(0);
    await page.reload();
    await expect(choice).toHaveValue('own');
    await expect(current).toHaveCount(0);

    // Back to no code: invoices of other specs print as before.
    await choice.selectOption('');
    await saveDesign(page);
    await page.reload();
    await expect(choice).toHaveValue('');
    await expect(own).toHaveCount(0);
});

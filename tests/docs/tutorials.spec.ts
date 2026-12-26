/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { expect as base, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { confirmWithCode, PASSWORD, totp, USERS } from '../e2e/support';

// The tutorials (docs/tutorials, S-1818) walked step by step: every text a step names has to be
// on the page when the step comes to it, and the picture of the step is taken on the way.
const expect = base.configure({ timeout: 30_000 });
test.use({ actionTimeout: 30_000 });
test.setTimeout(900_000);

// A person per language who signs in nowhere else in these tests (database/seeders/DocsSeeder.php).
const PEOPLE = { bs: 'invoices', en: 'projects', de: 'crm' } as const;
const APPROVERS = { bs: 'reports', en: 'users', de: 'audit' } as const;
type Locale = keyof typeof PEOPLE;

const WORDS = {
    bs: {
        client: 'Lipa primjer',
        work: 'Savjetovanje',
        day: 'Predaja',
        highlights: 'Prvi dio je gotov i predan.',
        risks: 'Pristup test sistemu još nedostaje.',
        next_steps: 'Drugi dio počinje u ponedjeljak.',
    },
    en: {
        client: 'Linden Example',
        work: 'Consulting',
        day: 'Handover',
        highlights: 'The first part is done and handed over.',
        risks: 'Access to the test system is still missing.',
        next_steps: 'The second part starts on Monday.',
    },
    de: {
        client: 'Linde Beispiel',
        work: 'Beratung',
        day: 'Übergabe',
        highlights: 'Der erste Teil ist fertig und übergeben.',
        risks: 'Der Zugang zum Testsystem fehlt noch.',
        next_steps: 'Der zweite Teil beginnt am Montag.',
    },
};

const today = new Date().toISOString().slice(0, 10);
const later = (days: number): string =>
    new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);

async function enter(page: Page, who: keyof typeof USERS): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(USERS[who].email);
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('login-button').click();
    await page.waitForURL('**/two-factor-challenge');
    await page.locator('#otp').pressSequentially(totp(USERS[who].secret));
    await page.locator('form button[type="submit"]').first().click();
    await page.waitForURL('**/dashboard');
}

/** A text of the program by its name, as docs/tutorials writes it: `crm:new`. */
function text(locale: Locale, id: string): string {
    const [file, key] = id.split(':');
    const folder = readdirSync('modules').find((name) =>
        existsSync(`modules/${name}/lang/${locale}/${file}.json`),
    );
    const strings = JSON.parse(
        readFileSync(`modules/${folder}/lang/${locale}/${file}.json`, 'utf8'),
    );

    return (strings.messages ?? strings)[key];
}

function walk(page: Page, locale: Locale, name: string) {
    const steps = readFileSync(`docs/tutorials/${locale}/${name}.md`, 'utf8')
        .split(/^## /m)
        .slice(1)
        .map((step) =>
            [...step.matchAll(/\{([a-z_]+:[a-z_.]+)\}/g)].map((m) => m[1]),
        );
    let met = new Set<string>();
    const here = async (): Promise<Locator> => {
        const dialog = page.getByRole('dialog');

        return (await dialog.count()) > 0
            ? dialog.last()
            : page.locator('body');
    };

    return {
        /** The text stands on the page. */
        async see(...ids: string[]): Promise<void> {
            for (const id of ids) {
                await expect(
                    page
                        .getByText(text(locale, id))
                        .filter({ visible: true })
                        .first(),
                    id,
                ).toBeVisible();
                met.add(id);
            }
        },
        /** The button or link with the text. */
        async press(id: string): Promise<void> {
            const name = text(locale, id);
            await page
                .getByRole('button', { name, exact: true })
                .or(page.getByRole('link', { name, exact: true }))
                .first()
                .click();
            met.add(id);
        },
        /** The field with the text as its label. */
        async field(id: string): Promise<Locator> {
            met.add(id);

            return (await here())
                .getByLabel(text(locale, id), { exact: true })
                .filter({ visible: true })
                .first();
        },
        /** The choice with the text, for `selectOption`. */
        choice(id: string): { label: string } {
            met.add(id);

            return { label: text(locale, id) };
        },
        /** The picture of a step, once everything it names was met. */
        async picture(step: number): Promise<void> {
            await page.evaluate(() =>
                (document.activeElement as HTMLElement | null)?.blur(),
            );
            await page.waitForLoadState('networkidle');
            await page.screenshot({
                path: `test-results/screens/${locale}/tutorial-${name}-${step}.png`,
                animations: 'disabled',
            });
        },
        /** Closes a step: a text it names that nobody met is a mistake in the tutorial. */
        done(step: number): void {
            expect(
                steps[step - 1].filter((id) => !met.has(id)),
                `${locale} ${name}, step ${step}`,
            ).toEqual([]);
            met = new Set();
        },
    };
}

for (const [locale, who] of Object.entries(PEOPLE) as [
    Locale,
    (typeof PEOPLE)[Locale],
][]) {
    test(`tutorials in ${locale}`, async ({ page, browser }) => {
        const words = WORDS[locale];
        const dialog = page.getByRole('dialog');
        const named = (name: string) => dialog.locator(`[name="${name}"]`);
        const cell = (project: string) =>
            page
                .locator('tbody tr')
                .filter({ hasText: project })
                .locator(`[data-test$="-${today}"]`);
        // The steps that several tutorials share.
        const newProject = async (
            at: ReturnType<typeof walk>,
            step: number,
            name: string,
            dates: boolean,
        ) => {
            await page.goto('/projects');
            await at.see('projects:title');
            await at.press('projects:new');
            await (await at.field('projects:field.name')).fill(name);
            await (
                await at.field('projects:field.company')
            ).selectOption({ label: words.client });

            if (dates) {
                await (await at.field('projects:field.start_date')).fill(today);
                await (
                    await at.field('projects:field.end_date')
                ).fill(later(60));
                await named('budget_minutes').fill('40');
            }

            await at.picture(step);
            await at.press('projects:save');
            await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
            at.done(step);
        };
        const newPackage = async (
            at: ReturnType<typeof walk>,
            step: number,
        ) => {
            await at.press('projects:new_package');
            await (await at.field('projects:field.name')).fill(words.work);
            await at.press('projects:save');
            await expect(dialog).toBeHidden();
            await at.picture(step);
            at.done(step);
        };

        await enter(page, who);
        await expect(page.locator('html')).toHaveAttribute('lang', locale);

        // From the first client to the first invoice.
        let at = walk(page, locale, 'first-invoice');
        await page.goto('/crm/companies');
        await at.see('crm:title');
        await at.press('crm:new');
        await (await at.field('crm:field.name')).fill(words.client);
        await at.see('crm:section.billing', 'crm:section.tax');
        await named('address.line1').fill('Primjer 1');
        await named('address.postal_code').fill('72270');
        await named('address.city').fill('Travnik');
        await named('address.country_code').selectOption('BA');
        await (await at.field('crm:field.tax_status')).selectOption('domestic');
        // The JIB of an invented business: without it no invoice can be issued.
        await named('tax.tax_number').fill('4200000000000');
        await at.picture(1);
        await at.press('crm:save');
        await expect(dialog).toBeHidden();
        at.done(1);

        const first = `${words.client} 1`;
        await newProject(at, 2, first, false);
        await newPackage(at, 3);

        await page.goto('/rates');
        await at.see('rates:title');
        await at.press('rates:new');
        await (
            await at.field('rates:field.kind')
        ).selectOption(at.choice('rates:kind.sales'));
        await (
            await at.field('rates:field.scope')
        ).selectOption(at.choice('rates:scope.company'));
        await named('scope_id').selectOption({ label: words.client });
        await (await at.field('rates:field.rate')).fill('60');
        await named('valid_from').fill(today);
        await at.picture(4);
        await at.press('rates:save');
        await expect(dialog).toBeHidden();
        at.done(4);

        await page.goto('/timesheets');
        await at.see('timesheets:title');
        await cell(first).fill('1');
        await cell(first).blur();
        await expect(page.getByTestId('saved')).toBeVisible();
        const note = await at.field('timesheets:note');
        await note.fill(words.work);
        await note.blur();
        await at.picture(5);
        at.done(5);

        await at.press('timesheets:submit');
        await page.waitForLoadState('networkidle');
        // Nobody approves their own time: somebody else does.
        const other = await (await browser.newContext()).newPage();
        await enter(other, APPROVERS[locale]);
        await other.goto('/timesheets/approvals');
        const asked = other.locator('tbody tr').filter({ hasText: first });
        const approving = walk(other, locale, 'first-invoice');
        await approving.see('timesheets:approvals.title');
        await asked.getByRole('checkbox').check();
        await approving.picture(6);
        await approving.press('timesheets:approvals.approve');
        await expect(asked).toHaveCount(0);
        await other.context().close();
        at.choice('timesheets:approvals.title');
        at.choice('timesheets:approvals.approve');
        at.choice('invoices:new_kind.free');
        at.done(6);

        await page.goto('/invoices');
        await at.see('invoices:title');
        await at.press('invoices:new');
        await at.press('invoices:new_kind.time');
        const project = named('project_id');
        await project.selectOption(
            (await project
                .locator('option')
                .filter({ hasText: first })
                .getAttribute('value')) ?? '',
        );
        await named('period_from').fill(today);
        await named('period_to').fill(today);
        await at.press('invoices:create');
        // One hour of 60.00 and 17 % VAT.
        await expect(page.getByTestId('gross')).toContainText(/70[.,]20/);
        await at.picture(7);
        at.done(7);

        await at.press('invoices:draft.preview');
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await at.press('invoices:fiscal');
        await named('fiscal_reference').fill('BF-1');
        await page.getByTestId('dialog-save').click();
        await expect(dialog).toBeHidden();
        await at.press('invoices:finalize');
        await confirmWithCode(page, who);
        await at.press('invoices:finalize');
        await at.picture(8);
        await page.getByTestId('dialog-save').click();
        await expect(
            page.getByRole('heading', { name: /INV-20/ }),
        ).toBeVisible();
        at.done(8);

        await at.see('invoices:send.title');
        await at.press('invoices:pay');
        await named('amount').fill('70,20');
        await page.getByTestId('dialog-save').click();
        await expect(dialog).toBeHidden();
        await at.see('invoices:status.paid');
        await at.picture(9);
        at.done(9);

        // A project from start to report.
        at = walk(page, locale, 'project-report');
        const second = `${words.client} 2`;
        await newProject(at, 1, second, true);
        const address = page.url();
        await at.see('projects:kickoff.title');
        await page.getByTestId('kickoff-point').first().check();
        await at.picture(2);
        at.done(2);
        await newPackage(at, 3);
        await at.see('projects:section.members');
        const person = await at.field('projects:field.user');
        await person.selectOption({ index: 1 });
        const role = await at.field('projects:field.role');
        await role.scrollIntoViewIfNeeded();
        await at.picture(4);
        await at.press('projects:add');
        await expect(person).toHaveValue('');
        at.done(4);
        await at.press('projects:plan.title');
        await at.press('projects:plan.milestone');
        await named('name').fill(words.day);
        await named('due_date').fill(later(30));
        await at.press('projects:save');
        await expect(dialog).toBeHidden();
        await at.picture(5);
        at.done(5);
        await page.goto(address);
        await at.press('projects:reports.title');
        await at.press('projects:reports.new');
        await named('period_from').fill(today);
        await named('period_to').fill(today);
        await (
            await at.field('projects:reports.field.health')
        ).selectOption('green');

        for (const id of ['highlights', 'risks', 'next_steps'] as const) {
            await (
                await at.field(`projects:reports.field.${id}`)
            ).fill(words[id]);
        }

        await at.picture(6);
        await at.press('projects:save');
        await expect(dialog).toBeHidden();
        at.done(6);
        page.once('dialog', (question) => question.accept());
        await at.press('projects:reports.approve');
        await at.see('projects:reports.download_pdf');
        await at.picture(7);
        at.done(7);

        // A week of an employee.
        at = walk(page, locale, 'employee-week');
        await page.goto('/timesheets');
        await at.see('timesheets:title');
        await at.picture(1);
        at.done(1);
        await cell(second).fill('1:30');
        await cell(second).blur();
        await expect(page.getByTestId('saved')).toBeVisible();
        await at.see('timesheets:undo');
        await at.picture(2);
        at.done(2);
        await cell(second).focus();
        const words2 = await at.field('timesheets:note');
        await words2.fill(words.day);
        await words2.blur();
        await at.picture(3);
        at.done(3);
        await page
            .locator('[name="work_package_id"]')
            .selectOption({ index: 1 });
        await at.press('timesheets:timer.start');
        await at.see('timesheets:timer.stop');
        await at.picture(4);
        page.once('dialog', (question) => question.accept());
        await at.press('timesheets:timer.discard');
        await expect(page.getByTestId('timer')).toHaveCount(0);
        at.done(4);
        await at.press('timesheets:submit');
        await page.waitForLoadState('networkidle');
        await at.picture(5);
        at.done(5);
        await page.goto('/absences');
        await at.see('absences:title');
        await at.press('absences:new');
        await named('start_date').fill(later(40));
        await named('end_date').fill(later(43));
        await at.picture(6);
        await at.press('absences:send');
        await expect(dialog).toBeHidden();
        at.done(6);
    });
}

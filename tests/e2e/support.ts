/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { createHmac } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';
import { expect } from '@playwright/test';
import type { BrowserContext, Locator, Page } from '@playwright/test';
import { E2E_ENV } from '../../playwright.config';

/** Synthetic users of database/seeders/E2eSeeder.php. */
export const PASSWORD = 'e2e-password-not-secret';
export const USERS = {
    bs: {
        email: 'e2e-bs@example.test',
        secret: 'JBSWY3DPEHPK3PXP',
        locale: 'bs',
    },
    ar: {
        email: 'e2e-ar@example.test',
        secret: 'GEZDGNBVGY3TQOJQ',
        locale: 'ar',
    },
    // The crawl's own user: a code is accepted once, tests run in parallel.
    crawl: {
        email: 'e2e-crawl@example.test',
        secret: 'KRSXG5DDOJQXOZBA',
        locale: 'bs',
    },
    crm: {
        email: 'e2e-crm@example.test',
        secret: 'MFRGGZDFMZTWQ2LK',
        locale: 'bs',
    },
    projects: {
        email: 'e2e-projects@example.test',
        secret: 'NBSWY3DPEHPK3PXA',
        locale: 'bs',
    },
    time: {
        email: 'e2e-time@example.test',
        secret: 'ONSWG4TFOQQHI33M',
        locale: 'bs',
    },
    invoices: {
        email: 'e2e-invoices@example.test',
        secret: 'PFXXK4RAONSWG4TF',
        locale: 'bs',
    },
    reports: {
        email: 'e2e-reports@example.test',
        secret: 'NVSXE5DFNZ2GK4TT',
        locale: 'bs',
    },
    audit: {
        email: 'e2e-audit@example.test',
        secret: 'MFSWS5DJNZTSA5DF',
        locale: 'bs',
    },
    access: {
        email: 'e2e-access@example.test',
        secret: 'ACCESSIBLEPAGESA',
        locale: 'bs',
    },
    setup: {
        email: 'e2e-setup@example.test',
        secret: 'SETUPBASICSPAGES',
        locale: 'bs',
    },
    newcomer: {
        email: 'e2e-newcomer@example.test',
        secret: 'FIRSTPAGEOFSOMEA',
        locale: 'bs',
    },
    dates: {
        email: 'e2e-dates@example.test',
        secret: 'DATESOFSOMEBODYX',
        locale: 'bs',
    },
    display: {
        email: 'e2e-display@example.test',
        secret: 'DISPLAYOFSOMEONE',
        locale: 'bs',
    },
    passkey: {
        email: 'e2e-passkey@example.test',
        secret: 'PASSKEYOFSOMEONE',
        locale: 'bs',
    },
    taxcase: {
        email: 'e2e-taxcase@example.test',
        secret: 'TAXCASEOFCLIENTA',
        locale: 'bs',
    },
    people: {
        email: 'e2e-people@example.test',
        secret: 'PERSONWHOLEAVESA',
        locale: 'bs',
    },
    roles: {
        email: 'e2e-roles@example.test',
        secret: 'ROLESANDRIGHTSOK',
        locale: 'bs',
    },
    guide: {
        email: 'e2e-guide@example.test',
        secret: 'GUIDEDTOURSTEPSA',
        locale: 'bs',
    },
    gantt: {
        email: 'e2e-gantt@example.test',
        secret: 'GANTTWITHAFINGER',
        locale: 'bs',
    },
    work: {
        email: 'e2e-work@example.test',
        secret: 'NF2GK3TFNZUXG5DB',
        locale: 'bs',
    },
    panel: {
        email: 'e2e-panel@example.test',
        secret: 'OBQW4ZLMEB2XGZLS',
        locale: 'bs',
    },
    users: {
        email: 'e2e-users@example.test',
        secret: 'KVZWK4TTEBUW45TJ',
        locale: 'bs',
    },
    // Absences, quotes and expenses: one asks, the other decides.
    flow: {
        email: 'e2e-flow@example.test',
        secret: 'GEZTGNRVGQ2DKOBX',
        locale: 'bs',
    },
    boss: {
        email: 'e2e-boss@example.test',
        secret: 'MZXW6YTBOI4DQOJW',
        locale: 'bs',
    },
    design: {
        email: 'e2e-design@example.test',
        secret: 'MRSXG2LHNYQHG4DF',
        locale: 'bs',
    },
    // Status reports: an administrator, and one who writes and approves but may not mail.
    copylead: {
        email: 'e2e-copylead@example.test',
        secret: 'COPYPROJECTLEADA',
        locale: 'bs',
    },
    status: {
        email: 'e2e-status@example.test',
        secret: 'ON2HE2LOM5ZXI4TJ',
        locale: 'bs',
    },
    reader: {
        email: 'e2e-reader@example.test',
        secret: 'ORSXG5BAON2HE2LO',
        locale: 'bs',
    },
    // Pages of release 0.16: an administrator (a) and a viewer without budget rights (v) per page.
    p28: {
        email: 'e2e-p28@example.test',
        secret: 'PAGESOFTIMEMONEY',
        locale: 'bs',
    },
    p28ar: {
        email: 'e2e-p28ar@example.test',
        secret: 'PAGESFROMTHERIGH',
        locale: 'ar',
    },
    desk: {
        email: 'e2e-desk@example.test',
        secret: 'REQUESTSOFCLIENT',
        locale: 'bs',
    },
    p29: {
        email: 'e2e-p29@example.test',
        secret: 'LEAVEBYTHEHOURAA',
        locale: 'bs',
    },
    p30: {
        email: 'e2e-p30@example.test',
        secret: 'ASSISTANTWORDSAA',
        locale: 'bs',
    },
    p30doc: {
        email: 'e2e-p30doc@example.test',
        secret: 'ASSISTANTPAPERAA',
        locale: 'bs',
    },
    p30photo: {
        email: 'e2e-p30photo@example.test',
        secret: 'ASSISTANTPHOTOAA',
        locale: 'bs',
    },
    p30ar: {
        email: 'e2e-p30ar@example.test',
        secret: 'ASSISTANTRIGHTAA',
        locale: 'ar',
    },
    // The first day of the service desk (service-start.spec.ts).
    deskstart: {
        email: 'e2e-deskstart@example.test',
        secret: 'FIRSTDAYOFDESKAA',
        locale: 'bs',
    },
    // Rules and service accounts (rules.spec.ts).
    p33: {
        email: 'e2e-p33@example.test',
        secret: 'RULESWITHOUTAMAN',
        locale: 'bs',
    },
    p33ar: {
        email: 'e2e-p33ar@example.test',
        secret: 'RULESFROMTHERIGH',
        locale: 'ar',
    },
    p29ar: {
        email: 'e2e-p29ar@example.test',
        secret: 'LEAVEFROMTHERIGH',
        locale: 'ar',
    },
    p34: {
        email: 'e2e-p34@example.test',
        secret: 'HOURSOFSOMEBODYA',
        locale: 'bs',
    },
    p34ar: {
        email: 'e2e-p34ar@example.test',
        secret: 'HOURSFROMTHERIGH',
        locale: 'ar',
    },
    p35: {
        email: 'e2e-p35@example.test',
        secret: 'PRODUCTWITHAGOAL',
        locale: 'bs',
    },
    p35ar: {
        email: 'e2e-p35ar@example.test',
        secret: 'PRODUCTFROMRIGHT',
        locale: 'ar',
    },
    what: {
        email: 'e2e-what@example.test',
        secret: 'WHATISTHISTHINGA',
        locale: 'bs',
    },
    whatar: {
        email: 'e2e-whatar@example.test',
        secret: 'WHATFROMTHERIGHT',
        locale: 'ar',
    },
    p16fa: {
        email: 'e2e-p16fa@example.test',
        secret: 'PAGEFIELDSADMINA',
        locale: 'bs',
    },
    p16fv: {
        email: 'e2e-p16fv@example.test',
        secret: 'PAGEFIELDSVIEWER',
        locale: 'bs',
    },
    p16pa: {
        email: 'e2e-p16pa@example.test',
        secret: 'PAGEPORTFOLIOADM',
        locale: 'bs',
    },
    p16pv: {
        email: 'e2e-p16pv@example.test',
        secret: 'PAGEPORTFOLIOVWR',
        locale: 'bs',
    },
    p16ha: {
        email: 'e2e-p16ha@example.test',
        secret: 'PAGEHISTORYADMIN',
        locale: 'bs',
    },
    p16hv: {
        email: 'e2e-p16hv@example.test',
        secret: 'PAGEHISTORYVIEWE',
        locale: 'bs',
    },
    p16ta: {
        email: 'e2e-p16ta@example.test',
        secret: 'PAGETASKSADMINAA',
        locale: 'bs',
    },
    p16tv: {
        email: 'e2e-p16tv@example.test',
        secret: 'PAGETASKSVIEWERA',
        locale: 'bs',
    },
    p16ca: {
        email: 'e2e-p16ca@example.test',
        secret: 'PAGECALENDARADMN',
        locale: 'bs',
    },
    payee: {
        email: 'e2e-payee@example.test',
        secret: 'PAYEEACCOUNTSAAA',
        locale: 'bs',
    },
    bank: {
        email: 'e2e-bank@example.test',
        secret: 'BANKSTATEMENTSAA',
        locale: 'bs',
    },
    banktransfer: {
        email: 'e2e-banktransfer@example.test',
        secret: 'BANKTRANSFERAAAA',
        locale: 'bs',
    },
    cash: {
        email: 'e2e-cash@example.test',
        secret: 'CASHBOOKENTRIESA',
        locale: 'bs',
    },
    p16cv: {
        email: 'e2e-p16cv@example.test',
        secret: 'PAGECALENDARVIEW',
        locale: 'bs',
    },
    // The preview beside the draft editor and the payment code of the design (invoice-preview.spec.ts).
    preview: {
        email: 'e2e-preview@example.test',
        secret: 'DRAFTPREVIEWAAAA',
        locale: 'bs',
    },
    qr: {
        email: 'e2e-qr@example.test',
        secret: 'PAYMENTQRCODEAAA',
        locale: 'bs',
    },
    // From booked time to a paid invoice, by two people (time-to-paid.spec.ts).
    worker: {
        email: 'e2e-worker@example.test',
        secret: 'BOOKSTIMEFORMEAA',
        locale: 'bs',
    },
    approver: {
        email: 'e2e-approver@example.test',
        secret: 'APPROVESTIMEAAAA',
        locale: 'bs',
    },
    tour: {
        email: 'e2e-tour@example.test',
        secret: 'TOURTOURTOURAAAA',
        locale: 'bs',
    },
    quotepreview: {
        email: 'e2e-quotepreview@example.test',
        secret: 'QUOTEPREVIEWAAAA',
        locale: 'bs',
    },
    // The page of the work roles (work-roles.spec.ts, S-1746).
    workroles: {
        email: 'e2e-workroles@example.test',
        secret: 'WORKROLESPAGEAAA',
        locale: 'bs',
    },
    // Release 0.18: supplier invoices, the import of clients and time on a task in a job role, one user per test.
    supplier: {
        email: 'e2e-supplier@example.test',
        secret: 'SUPPLIERBANKPAID',
        locale: 'bs',
    },
    supplierpaid: {
        email: 'e2e-supplierpaid@example.test',
        secret: 'SUPPLIERPAIDHAND',
        locale: 'bs',
    },
    clientimport: {
        email: 'e2e-clientimport@example.test',
        secret: 'CLIENTIMPORTCSVA',
        locale: 'bs',
    },
    taskrole: {
        email: 'e2e-taskrole@example.test',
        secret: 'TASKJOBROLETWOAA',
        locale: 'bs',
    },
    // Functions of 0.17 without a browser test before: the menu, payments received and what follows an accepted quote.
    menu: {
        email: 'e2e-menu@example.test',
        secret: 'MENUSEARCHFIELDA',
        locale: 'bs',
    },
    paymentin: {
        email: 'e2e-paymentin@example.test',
        secret: 'PAYMENTSRECEIVED',
        locale: 'bs',
    },
    workflow: {
        email: 'e2e-workflow@example.test',
        secret: 'WORKFLOWDRAWINGA',
        locale: 'bs',
    },
    delivery: {
        email: 'e2e-delivery@example.test',
        secret: 'DELIVERYNOTESAAA',
        locale: 'bs',
    },
    // Lost the phone: signs in with RECOVERY_CODES (BL-077).
    phone: {
        email: 'e2e-phone@example.test',
        secret: 'OBUG63TFONQW24DM',
        locale: 'bs',
    },
    // The phone-width pages (phone.spec.ts): no other spec signs in as this user.
    phone375: {
        email: 'e2e-phone375@example.test',
        secret: 'PHONEWIDTHSHEETS',
        locale: 'bs',
    },
    // Release 0.27: the page of a customer, and the only person of the company small.localhost.
    customerpage: {
        email: 'e2e-customerpage@example.test',
        secret: 'CUSTOMERPAGEAAAA',
        locale: 'bs',
    },
    small: {
        email: 'e2e-small@example.test',
        secret: 'SMALLCOMPANYAAAA',
        locale: 'bs',
    },
} as const;

/**
 * The day of the seeded vacation in the team calendar (YYYY-MM-DD, the first
 * Wednesday of the month after the seeding, E2eSeeder). Read from the seeded
 * database, never computed from the clock of the test: a server that is reused
 * after a month end was seeded in the month before.
 */
export function seededVacationDay(): string {
    const database = new DatabaseSync(E2E_ENV.DB_DATABASE, {
        readOnly: true,
        timeout: 5_000,
    });

    try {
        const row = database
            .prepare(
                "select r.start_date as day from absence_requests r join users u on u.id = r.user_id where u.email = ? and r.type = 'vacation' order by r.id limit 1",
            )
            .get(USERS.p16ca.email) as { day: string } | undefined;

        if (!row) {
            throw new Error('The seeded vacation of p16ca is missing.');
        }

        return String(row.day).slice(0, 10);
    } finally {
        database.close();
    }
}

/**
 * Switches the license and modules on or off (E2eSeeder::business()), without a name that of supplier invoices.
 * Off is what every other spec expects: the Community edition.
 */
export function business(
    on: boolean,
    modules: readonly string[] = ['einvoice_inbound'],
): void {
    const database = new DatabaseSync(E2E_ENV.DB_DATABASE, { timeout: 5_000 });

    try {
        const changed = [
            'update instance_licenses set is_active = ?',
            ...modules.map(
                () =>
                    'update tenant_modules set enabled = ? where module_key = ?',
            ),
        ].map(
            (sql, i) =>
                database
                    .prepare(sql)
                    .run(
                        ...(i === 0
                            ? [on ? 1 : 0]
                            : [on ? 1 : 0, modules[i - 1]]),
                    ).changes,
        );

        if (changed.some((rows) => Number(rows) !== 1)) {
            throw new Error('The seeded license or its module is missing.');
        }
    } finally {
        database.close();
    }
}

/** The visible buttons and fields of an area lower than 40 px; a checkbox or radio counts through its label, a link only as a button. */
export async function lowControls(area: Locator): Promise<string[]> {
    // A dialog that still grows into place measures too small.
    await area.evaluate((e) =>
        Promise.all(e.getAnimations().map((animation) => animation.finished)),
    );

    return area
        .locator(
            'button, a[data-slot="button"], select, textarea, summary, input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not(.sr-only), label:has(input[type="checkbox"], input[type="radio"])',
        )
        .evaluateAll((controls) =>
            controls.flatMap((e) => {
                const { height } = e.getBoundingClientRect();

                return height && height < 39.5
                    ? [
                          `${e.tagName.toLowerCase()} "${e.getAttribute('name') ?? e.textContent?.trim()}" is ${Math.round(height)} px high`,
                      ]
                    : [];
            }),
        );
}

/** The lowest link of a list in pixels: a finger has to hit it. */
export const lowestLink = (page: Page): Promise<number> =>
    page
        .locator('main tbody a')
        .evaluateAll((links) =>
            Math.min(...links.map((e) => e.getBoundingClientRect().height)),
        );

/** How many pixels the page is wider than the screen; nothing may stick out sideways. */
export const sideways = (page: Page): Promise<number> =>
    page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );

/** Recovery codes of the user `phone` (E2eSeeder::RECOVERY_CODES). */
export const RECOVERY_CODES = [
    'e2e-recovery-1',
    'e2e-recovery-2',
    'e2e-recovery-3',
] as const;

export type TestUser = keyof typeof USERS;
export type TestLocale = 'bs' | 'ar';

function base32(secret: string): Buffer {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';

    for (const char of secret.replace(/=+$/, '').toUpperCase()) {
        bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
    }

    const bytes = bits.match(/.{8}/g) ?? [];

    return Buffer.from(bytes.map((byte) => parseInt(byte, 2)));
}

/** RFC 6238 code (SHA-1, 6 digits, 30 seconds), as an authenticator app shows it. */
export function totp(secret: string, now = Date.now()): string {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(now / 1000 / 30)));

    const hmac = createHmac('sha1', base32(secret)).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const code = (hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;

    return code.toString().padStart(6, '0');
}

/** Sign in with password and authenticator code; ends on the dashboard, or on the page a new person sees first. */
export async function signIn(
    page: Page,
    who: TestUser,
    first = '**/dashboard',
): Promise<void> {
    const user = USERS[who];

    await page.goto('/login');
    await page.locator('#email').fill(user.email);
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('login-button').click();

    await page.waitForURL('**/two-factor-challenge');
    await page.locator('#otp').pressSequentially(totp(user.secret));
    await page.locator('form button[type="submit"]').first().click();

    await page.waitForURL(first);
    // The string bundle of the user's language follows the first page.
    await page.waitForLoadState('networkidle');
    await expect(page.locator('html')).toHaveAttribute('lang', user.locale);
}

/**
 * Confirm a protected action with the next code of the authenticator app: the
 * current one was used up by the sign-in, and the password is not accepted.
 */
export async function confirmWithCode(
    page: Page,
    who: TestUser,
): Promise<void> {
    await page
        .locator('#confirm-code')
        .fill(totp(USERS[who].secret, Date.now() + 30_000));
    await page.getByTestId('confirm-password-button').click();
}

/** The same question when a save asks it: a dialog on the page itself, so what was typed stays (S-1712). */
export async function confirmOnPage(page: Page, who: TestUser): Promise<void> {
    await page
        .locator('#confirm-again')
        .fill(totp(USERS[who].secret, Date.now() + 30_000));
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
}

/** A finger on a page of a touch screen; without a point it is lifted. */
export async function fingerOn(context: BrowserContext, page: Page) {
    const session = await context.newCDPSession(page);

    return (type: 'touchStart' | 'touchMove' | 'touchEnd', x = 0, y = 0) =>
        session.send('Input.dispatchTouchEvent', {
            type,
            touchPoints: type === 'touchEnd' ? [] : [{ x, y }],
        });
}

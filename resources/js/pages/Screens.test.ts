/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import About from './About.vue';
import Dashboard from './Dashboard.vue';
import Audit from './admin/Audit.vue';
import ConfirmPassword from './auth/ConfirmPassword.vue';
import ApiTokens from './settings/ApiTokens.vue';
import Notifications from './settings/Notifications.vue';
import Profile from './settings/Profile.vue';

/*
 * Behaviour of single screens (release 0.16 UI fixes): what a person sees or
 * can do, with Inertia and the string helpers replaced by stand-ins.
 */

const { back, visit } = vi.hoisted(() => ({ back: vi.fn(), visit: vi.fn() }));
const pageProps = {
    auth: {
        user: {
            name: 'Test',
            email: 'test@example.test',
            email_verified_at: 'x',
        },
        permissions: [],
    },
    errors: {},
};

// Stand-ins for the Inertia components, not components of the app.
/* eslint-disable vue/one-component-per-file */
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h, reactive } = await import('vue');

    return {
        Head: defineComponent({ render: () => null }),
        Link: defineComponent({
            props: { href: { type: [String, Object], default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h(
                        'a',
                        {
                            href:
                                typeof props.href === 'string'
                                    ? props.href
                                    : '',
                        },
                        slots.default?.(),
                    ),
        }),
        Form: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h(
                        'form',
                        slots.default?.({ errors: {}, processing: false }),
                    ),
        }),
        router: { post: vi.fn(), delete: vi.fn(), get: vi.fn(), visit },
        usePage: () => ({ props: pageProps, flash: {} }),
        resetLayoutProps: vi.fn(),
        setLayoutProps: vi.fn(),
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
                put: vi.fn(),
                reset: vi.fn(),
            }),
    };
});
vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    hasString: () => false,
}));
vi.mock('@/i18n/formats', () => ({
    formatsMeta: () => ({
        locale: 'en-GB',
        timeZone: 'UTC',
        datePattern: null,
    }),
    formatDate: (value: string) => value,
    formatDateTime: (value: string) => value,
    formatDay: (value: string) => value,
    formatMoney: (value: number) => String(value),
    formatMonth: (value: string) => value,
    formatsLocale: () => 'en',
}));

const global = {
    mocks: { $t: (key: string) => key },
    directives: { focus: {} },
};

describe('confirmation of the password', () => {
    it('can be left again: back in the history, else to the dashboard', async () => {
        const wrapper = mount(ConfirmPassword, { global });
        vi.spyOn(window.history, 'back').mockImplementation(back);

        Object.defineProperty(window.history, 'length', {
            value: 3,
            configurable: true,
        });
        await wrapper
            .get('[data-test="confirm-password-back"]')
            .trigger('click');
        expect(back).toHaveBeenCalledOnce();

        Object.defineProperty(window.history, 'length', {
            value: 1,
            configurable: true,
        });
        await wrapper
            .get('[data-test="confirm-password-back"]')
            .trigger('click');
        expect(visit).toHaveBeenCalledOnce();
    });
});

describe('audit log', () => {
    const entries = (nextUrl: string | null) => ({
        data: [
            {
                seq: 1,
                occurred_at: '2026-12-01T10:00:00Z',
                actor: { type: 'user', id: 'u1', name: 'Test' },
                action: 'users.profile_updated',
                subject: { type: 'user', id: '01HZX3Q8M4K9T6V2B7N5C1D0EF' },
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: nextUrl,
    });

    it('pages with strings the browser has, and shows a short object with the full id on hover', () => {
        const wrapper = mount(Audit, {
            global,
            props: {
                entries: entries('/admin/audit?page=2'),
                filters: { from: null, to: null, actor: null, action: null },
                actions: [],
                actors: [],
                integrity: null,
                canExport: false,
            },
        });

        expect(wrapper.text()).toContain('core:audit.page.next');
        expect(wrapper.text()).not.toContain('core:pagination');

        const object = wrapper.get('[data-test="audit-entries"] span[title]');
        expect(object.text().replace(/\s+/g, ' ')).toBe('user …N5C1D0EF');
        expect(object.attributes('title')).toBe(
            'user 01HZX3Q8M4K9T6V2B7N5C1D0EF',
        );
    });
});

describe('api tokens', () => {
    const scopes = [
        { value: 'core:read', label: 'Read' },
        { value: 'core:write', label: 'Write' },
        { value: 'timesheets:read', label: 'Hours read' },
        { value: 'timesheets:issue', label: 'Issue' },
    ];

    it('groups the scopes by area and ticks all that only read with one button', async () => {
        const wrapper = mount(ApiTokens, {
            global,
            props: { tokens: [], scopes, defaultDays: 30, maxDays: 365 },
        });

        expect(wrapper.findAll('[role="group"]')).toHaveLength(2);

        await wrapper.get('[data-test="scopes-read-only"]').trigger('click');
        const ticked = wrapper
            .findAll('input[type="checkbox"]')
            .filter((box) => (box.element as HTMLInputElement).checked)
            .map((box) => (box.element as HTMLInputElement).value);

        expect(ticked).toEqual(['core:read', 'timesheets:read']);
    });

    it('shows the list, or an empty state, before the form', () => {
        const wrapper = mount(ApiTokens, {
            global,
            props: { tokens: [], scopes, defaultDays: 30, maxDays: 365 },
        });
        const html = wrapper.html();

        expect(wrapper.find('[data-slot="empty-state"]').exists()).toBe(true);
        expect(html.indexOf('data-slot="empty-state"')).toBeLessThan(
            html.indexOf('create-token-button'),
        );
    });
});

describe('notification settings', () => {
    const types = [
        {
            type: 'core.two_factor_reset',
            label: 'Two-factor setup removed',
            mandatory: true,
            mail: true,
            frequency: 'instant' as const,
        },
        {
            type: 'core.comment',
            label: 'Comment',
            mandatory: false,
            mail: true,
            frequency: 'digest' as const,
        },
    ];

    it('says once that security notices are always sent, and offers a choice only for the others', () => {
        const wrapper = mount(Notifications, {
            global,
            props: { types, emailEnabled: true },
        });

        expect(
            wrapper.findAll('[data-test="notifications-always"]'),
        ).toHaveLength(1);
        expect(
            wrapper.text().match(/core:notifications.settings.mandatory/g),
        ).toHaveLength(1);
        expect(wrapper.findAll('select')).toHaveLength(1);
        expect(wrapper.get('select').attributes('disabled')).toBeUndefined();
    });
});

describe('profile', () => {
    it('asks for the confirmation only once the address changes', async () => {
        const wrapper = mount(Profile, {
            global: {
                ...global,
                stubs: { DeleteUser: true, PasswordInput: true },
            },
            props: {
                locale: null,
                locales: [],
                formatLocale: null,
                formatOptions: [],
                timezone: null,
                timezones: [],
                tenantTimezone: 'UTC',
                acceptsCode: false,
                skills: [],
                languages: [],
            },
        });

        expect(
            wrapper.find('[data-test="current-password-field"]').exists(),
        ).toBe(false);

        await wrapper.get('input[name="email"]').setValue('new@example.test');
        expect(
            wrapper.find('[data-test="current-password-field"]').exists(),
        ).toBe(true);

        await wrapper.get('input[name="email"]').setValue('test@example.test');
        expect(
            wrapper.find('[data-test="current-password-field"]').exists(),
        ).toBe(false);
    });
});

describe('dashboard', () => {
    const base = {
        actions: [],
        charts: [],
        tasks: null,
        news: [],
        events: [],
        steps: [
            {
                label: 'core:dashboard.step.team',
                href: '/a',
                done: true,
                skipped: false,
            },
            {
                label: 'core:dashboard.step.other',
                href: '/b',
                done: false,
                skipped: false,
            },
        ],
    };

    it('has a visible title, folds done steps away and offers booking time only with the hours card', async () => {
        const without = mount(Dashboard, {
            global,
            props: {
                ...base,
                cards: [{ label: 'x', value: '1', href: '/projects' }],
            },
        });

        expect(without.get('h1').classes()).not.toContain('sr-only');
        expect(without.find('[data-test="book-time"]').exists()).toBe(false);
        expect(
            without
                .find('[data-test="step-core:dashboard.step.team"]')
                .exists(),
        ).toBe(false);

        await without.get('[data-test="steps-done-toggle"]').trigger('click');
        expect(
            without
                .get('[data-test="steps-done-toggle"]')
                .attributes('aria-expanded'),
        ).toBe('true');
        expect(
            without
                .find('[data-test="step-core:dashboard.step.team"]')
                .exists(),
        ).toBe(true);

        const withHours = mount(Dashboard, {
            global,
            props: {
                ...base,
                cards: [{ label: 'x', value: '1:00', href: '/timesheets' }],
            },
        });
        expect(withHours.get('[data-test="book-time"]').text()).toContain(
            'core:dashboard.book_time',
        );
    });

    it('shows what needs action above the chart of the year (tablet upright)', () => {
        const wrapper = mount(Dashboard, {
            global: { ...global, stubs: { DashboardResult: true } },
            props: {
                ...base,
                steps: [],
                result: {},
                cards: [{ label: 'x', value: '3', href: '/invoices' }],
            } as never,
        });
        const html = wrapper.html();

        expect(html.indexOf('href="/invoices"')).toBeGreaterThan(-1);
        expect(html.indexOf('href="/invoices"')).toBeLessThan(
            html.indexOf('dashboard-result-stub'),
        );
    });

    it('marks a card that needs attention with an icon on small screens, not by colour alone', () => {
        const wrapper = mount(Dashboard, {
            global,
            props: {
                ...base,
                steps: [],
                cards: [
                    { label: 'x', value: '3', href: '/invoices', alert: true },
                ],
            },
        });

        expect(
            wrapper
                .findAll('ul svg.lucide')
                .some((icon) => icon.classes().includes('xl:hidden')),
        ).toBe(true);
    });
});

describe('about', () => {
    it('shows the first rows of a long table until "Show all" is pressed', async () => {
        const rows = '<tr><td>x</td></tr>'.repeat(20);
        const wrapper = mount(About, {
            global,
            props: {
                product: 'Product',
                version: null,
                news: { title: 'News', limits_title: 'Limits', limits: [] },
                releases: [
                    {
                        version: '0.16.0',
                        html: `<table><thead><tr><th>A</th></tr></thead><tbody>${rows}</tbody></table>`,
                    },
                    { version: '0.15.0', html: '<p>Short</p>' },
                ],
                poweredBy: null,
                licensor: {},
                licenses: { program: 'X', commercial: false, parts: [] },
            },
        });

        expect(
            wrapper.get('.release-notes').attributes('data-collapsed'),
        ).toBeDefined();
        const toggle = wrapper.get('[data-test="release-toggle"]');
        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(wrapper.findAll('[data-test="release-toggle"]')).toHaveLength(1);

        await toggle.trigger('click');
        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(
            wrapper.get('.release-notes').attributes('data-collapsed'),
        ).toBeUndefined();
    });
});

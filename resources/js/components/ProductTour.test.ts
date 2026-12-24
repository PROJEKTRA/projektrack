/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import HelpPanel from './HelpPanel.vue';
import ProductTour from './ProductTour.vue';
import AppSidebarLayout from '@/layouts/app/AppSidebarLayout.vue';
import { welcome, welcomeSteps } from '@/lib/welcome';

const inertia = vi.hoisted(() => ({
    page: {} as {
        component: string;
        props: {
            auth: {
                user: { id: string; tour_seen_at: string | null };
                permissions: string[];
                permissionsAnywhere: string[];
            };
        };
    },
}));
const send = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async () => {
    const { h, reactive } = await import('vue');
    inertia.page = reactive({
        component: 'Dashboard',
        props: {
            auth: {
                user: { id: '', tour_seen_at: null },
                permissions: [],
                permissionsAnywhere: [],
            },
        },
    }) as typeof inertia.page;

    return {
        usePage: () => inertia.page,
        router: { visit: vi.fn() },
        Link: (
            props: { href: string },
            { slots }: { slots: { default?: () => string[] } },
        ) => h('a', { href: props.href }, slots.default?.()),
    };
});
vi.mock('@/lib/requestJson', () => ({ requestJson: send }));

const MEMBER = [
    'timesheets.view',
    'timesheets.book',
    'work.view',
    'projects.view',
    'absences.request',
];
const ADMIN = [
    ...MEMBER,
    'timesheets.approve',
    'quotes.view',
    'invoices.view',
    'core.settings.manage',
    'core.users.manage',
];
const names = (permissions: string[]) =>
    welcomeSteps(permissions, permissions).map((s) => s.title.split('.')[2]);

describe('the steps of the short tour', () => {
    it('show a team member booking time and tasks, and no administration', () => {
        expect(names(MEMBER)).toEqual([
            'overview',
            'time',
            'tasks',
            'projects',
            'absences',
            'help',
        ]);
    });

    it('show an administrator approvals, invoices and the set-up', () => {
        expect(names(ADMIN)).toEqual([
            'time',
            'tasks',
            'approvals',
            'sales',
            'setup',
            'help',
        ]);
    });

    it('follow what the person may do', () => {
        expect(names(['quotes.view'])).toContain('quotes');
        expect(names(['invoices.view'])).toContain('invoices');
        expect(names(['core.users.manage'])).toContain('people');
        expect(names(['timesheets.view'])).not.toContain('time');
        // Also what only a project role gives.
        expect(
            welcomeSteps([], ['timesheets.approve']).map((s) => s.title),
        ).toContain('core:tour.welcome.approvals.title');
    });

    it('are four to six for anyone', () => {
        for (let n = 0; n <= ADMIN.length; n++) {
            const count = names(ADMIN.slice(0, n)).length;
            expect(count).toBeGreaterThanOrEqual(4);
            expect(count).toBeLessThanOrEqual(6);
        }

        expect(names([])).toEqual([
            'overview',
            'search',
            'notifications',
            'help',
        ]);
    });

    it('have their texts in the three languages', () => {
        const all = [...welcomeSteps([], []), ...welcomeSteps(ADMIN, ADMIN)];
        const more = ['quotes', 'invoices', 'people', 'projects', 'absences'];

        for (const language of ['en', 'bs', 'de']) {
            const texts = JSON.parse(
                readFileSync(`lang/${language}/core.json`, 'utf8'),
            );

            for (const key of [
                ...all.flatMap((s) => [s.title, s.text]),
                ...more.flatMap((m) => [
                    `core:tour.welcome.${m}.title`,
                    `core:tour.welcome.${m}.text`,
                ]),
            ]) {
                expect(texts).toHaveProperty([key.replace('core:', '')]);
            }
        }
    });
});

describe('the card of the short tour', () => {
    let wrapper: VueWrapper;
    let person = 0;
    const card = () =>
        document.querySelector<HTMLElement>('[data-test="product-tour"]');
    const button = (name: string) =>
        document.querySelector<HTMLButtonElement>(
            `[data-test="product-tour-${name}"]`,
        )!;
    const press = async (name: string) => {
        button(name).click();
        await flushPromises();
    };
    const escape = async (on: Element = document.body) => {
        on.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await nextTick();
    };
    const global = { mocks: { $t: (id: string) => id } };
    const show = async (seen: string | null = null) => {
        inertia.page.props.auth.user.tour_seen_at = seen;
        wrapper = mount(ProductTour, { attachTo: document.body, global });
        await nextTick();
    };

    beforeEach(() => {
        send.mockClear();
        welcome.value = null;
        inertia.page.component = 'Dashboard';
        // A person of their own each time: what one closed stays closed.
        inertia.page.props.auth.user = {
            id: `u${++person}`,
            tour_seen_at: null,
        };
        inertia.page.props.auth.permissions = MEMBER;
        inertia.page.props.auth.permissionsAnywhere = MEMBER;
    });
    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('starts by itself the first time, as a card that takes no focus and blocks nothing', async () => {
        await show();

        expect(card()?.getAttribute('aria-modal')).toBe('false');
        expect(card()?.textContent).toContain(
            'core:tour.welcome.overview.title',
        );
        expect(card()?.contains(document.activeElement)).toBe(false);
        expect(document.body.style.pointerEvents).toBe('');
        expect(send).not.toHaveBeenCalled();
    });

    it('does not start by itself for who saw it, nor over the second factor', async () => {
        await show('2026-12-01T00:00:00Z');
        expect(card()).toBeNull();
        wrapper.unmount();

        inertia.page.component = 'settings/Security';
        await show();
        expect(card()).toBeNull();

        inertia.page.component = 'Dashboard';
        await nextTick();
        expect(card()).not.toBeNull();
    });

    it('goes on and back, links to the place and is finished at the end', async () => {
        await show();
        expect(button('back')).toBeNull();

        await press('next');
        expect(card()?.textContent).toContain('core:tour.welcome.time.text');
        expect(card()?.querySelector('a')?.getAttribute('href')).toContain(
            '/timesheets/day',
        );

        await press('back');
        expect(card()?.textContent).toContain(
            'core:tour.welcome.overview.text',
        );

        for (let i = 0; i < 5; i++) {
            await press('next');
        }

        expect(button('next').textContent).toContain('core:tour.done');
        expect(card()?.querySelector('a')).toBeNull();
        await press('next');
        expect(card()).toBeNull();
        expect(send).toHaveBeenCalledOnce();
        expect(send.mock.calls[0]?.slice(0, 2)).toEqual(['POST', '/me/tour']);
    });

    it('keeps the focus on the card when the pressed button goes away', async () => {
        await show();
        await press('next');
        button('back').focus();
        await press('back');

        expect(document.activeElement).toBe(card());
    });

    it.each(['skip', 'Escape'])(
        'closes by %s, is remembered and does not come back',
        async (way) => {
            await show();
            await (way === 'skip' ? press('skip') : escape());

            expect(card()).toBeNull();
            expect(send).toHaveBeenCalledOnce();

            // The next page may still hold the person as before.
            wrapper.unmount();
            await show();
            expect(card()).toBeNull();
        },
    );

    it('leaves Escape to a field or an open dialog of the page', async () => {
        document.body.innerHTML = '<input id="field">';
        await show();
        await escape(document.getElementById('field')!);
        expect(card()).not.toBeNull();

        const dialog = document.createElement('div');
        dialog.setAttribute('role', 'dialog');
        document.body.append(dialog);
        await escape();
        expect(card()).not.toBeNull();
        expect(send).not.toHaveBeenCalled();

        dialog.remove();
        await escape();
        expect(card()).toBeNull();
    });

    it('starts again from the help, also for who saw it', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false }));
        await show('2026-12-01T00:00:00Z');
        const help = mount(HelpPanel, { attachTo: document.body, global });
        await help.find('[data-test="help"]').trigger('click');
        await flushPromises();
        document
            .querySelector<HTMLButtonElement>('[data-test="tour-welcome"]')!
            .click();
        await flushPromises();

        expect(card()?.textContent).toContain(
            'core:tour.welcome.overview.title',
        );
        help.unmount();
        vi.unstubAllGlobals();
    });
});

it('leaves room under the page while the card is up, so no button stays covered', async () => {
    const page = shallowMount(AppSidebarLayout, {
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
    const room = () => page.find('[data-test="tour-room"]').exists();

    welcome.value = null;
    await nextTick();
    expect(room()).toBe(false);

    welcome.value = { user: 'u1', at: 0 };
    await nextTick();
    expect(room()).toBe(true);
    welcome.value = null;
});

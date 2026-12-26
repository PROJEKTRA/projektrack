// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.

import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import Dunning from './Dunning.vue';

type Options = { onError: () => void; onSuccess: () => void };
const sent = vi.hoisted(() => [] as { data: object; options: Options }[]);
const flash = vi.hoisted(() => ({}) as { new_recipients?: string[] });

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    router: {},
    usePage: () => ({ flash }),
    useForm: (data: object) => {
        let change = (d: object): object => d;
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            transform: (by: (d: object) => object) => {
                change = by;

                return form;
            },
            post: (_: string, options: Options) =>
                sent.push({ data: change({ ...data }), options }),
        });

        return form;
    },
}));

beforeEach(() => {
    sent.length = 0;
    delete flash.new_recipients;
});

it('names addresses that are new for a customer and sends to them only once they were looked at (S-1845)', async () => {
    const row = {
        invoice_id: '01',
        number: 'RE-1',
        company: 'Demo',
        due_date: '2026-10-15',
        overdue_days: 7,
        open_minor: 100,
        currency: 'EUR',
        last: null,
        next: 1,
        next_on: '2026-10-22',
        ready: true,
        undelivered: false,
        hold: null,
    };
    const page = shallowMount(Dunning, {
        props: {
            overdue: [row],
            notices: [],
            hasLevels: true,
            canRun: true,
            canManage: false,
            canSeeInvoices: false,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Button: { template: '<button><slot /></button>' } },
        },
    });
    const send = async (): Promise<void> => {
        await page.find('[data-test="issue-send"]').trigger('click');
    };
    const box = () => page.find('[data-test="new-address"]');

    await page.find('tbody input[type="checkbox"]').setValue(true);
    await send();
    expect(sent[0].data).toMatchObject({ confirmed_recipients: [] });
    expect(box().exists()).toBe(false);

    flash.new_recipients = ['fresh@else.test'];
    sent[0].options.onError();
    await nextTick();
    expect(box().text()).toContain('fresh@else.test');
    await box().find('input').setValue(true);
    await send();
    expect(sent[1].data).toMatchObject({
        confirmed_recipients: ['fresh@else.test'],
    });

    // Another address came in: what was looked at before says nothing about it.
    flash.new_recipients = ['fresh@else.test', 'other@else.test'];
    sent[1].options.onError();
    await nextTick();
    await send();
    expect(sent[2].data).toMatchObject({ confirmed_recipients: [] });

    sent[2].options.onSuccess();
    await nextTick();
    expect(box().exists()).toBe(false);
});

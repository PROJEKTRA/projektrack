/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { router } from '@inertiajs/vue3';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import Quote from './Quote.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

/* S-1946: what a person saw is what they send or decide on, also when the page is read anew behind the dialog. */

const post = vi.spyOn(router, 'post').mockImplementation(() => {});
beforeEach(() => post.mockClear());

const version = (with_: object = {}) => ({
    version: 1,
    seen: 'first',
    status: 'draft',
    valid_until: '2026-12-01',
    intro: null,
    closing: null,
    discount: '0',
    subtotal_minor: 100,
    discount_minor: 0,
    net_minor: 100,
    gross_minor: 117,
    buyer: { name: 'Demo d.o.o.', address: 'Ulica 1' },
    decided_on: null,
    decided_name: null,
    decision_note: null,
    online: null,
    files: [],
    problems: [],
    tax_changes: false,
    lines: [],
    ...with_,
});

function page(shown: ReturnType<typeof version>) {
    return shallowMount(Quote, {
        props: {
            quote: {
                id: '01m9tesfy87850wf1hwsjbwp0w',
                number: 'Q-1',
                title: 'Rollout',
                currency: 'BAM',
                versions: [{ version: 1, status: shown.status }],
            },
            version: shown,
            roles: [],
            companies: [],
            recipients: ['ana@customer.example'],
            deliveries: [],
            today: '2026-11-05',
            projectFields: [],
            link: null,
            linkUntil: null,
            hasLinks: false,
            linkNeedsRecipient: false,
            can: {
                create: true,
                send: true,
                convert: true,
                invoice: true,
                costs: false,
                contacts: false,
            },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open', 'title'],
                    template:
                        '<form v-if="open" :name="title" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
}

type Visit = [
    string,
    Record<string, unknown>,
    { onError: (errors: Record<string, string>) => void },
];

const press = (w: ReturnType<typeof page>, name: string) =>
    w
        .findAllComponents(Button)
        .find((b) => b.attributes('data-test') === name)!
        .vm.$emit('click');

async function submit(w: ReturnType<typeof page>): Promise<Visit> {
    await w.find('form').trigger('submit');

    return post.mock.calls.at(-1) as unknown as Visit;
}

it('sends the mark of what was shown when the dialog opened, also after a refused address', async () => {
    const w = page(version());
    press(w, 'send-quote');
    await flushPromises();
    const [, first, visit] = await submit(w);
    expect(first.seen).toBe('first');

    // A colleague changed the customer; the answer is only about the address.
    await w.setProps({ version: version({ seen: 'second' }) } as never);
    visit.onError({ 'recipients.0': 'wrong' });
    await flushPromises();
    const [, again, refused] = await submit(w);
    expect(again.seen).toBe('first');

    // Now the change is said and shown, and the next click stands for it.
    refused.onError({ quote: 'changed: the customer' });
    await flushPromises();
    expect(w.find('[data-test="send-changed"]').exists()).toBe(true);
    expect((await submit(w))[1].seen).toBe('second');
});

it('decides on the version that was shown when the dialog opened', async () => {
    const w = page(version({ status: 'sent' }));
    press(w, 'decide-quote');
    await flushPromises();
    await w.setProps({
        version: version({ version: 2, status: 'sent', seen: 'second' }),
    } as never);
    expect((await submit(w))[1].version).toBe(1);
});

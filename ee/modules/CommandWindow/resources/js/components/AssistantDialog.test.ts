// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { assistantOpen, assistantText, forgetAssistant } from '@/lib/assistant';
import type { Proposed } from '../talk';
import AssistantDialog from './AssistantDialog.vue';

const http = vi.hoisted(() => ({
    requestJson: vi.fn(),
    decideAi: vi.fn(),
    reload: vi.fn(),
}));
vi.mock('@/lib/requestJson', () => ({ requestJson: http.requestJson }));
vi.mock('@/lib/ai', () => ({ decideAi: http.decideAi }));
vi.mock('@/i18n/strings', () => ({
    t: (key: string, args?: object) =>
        args ? `${key} ${JSON.stringify(args)}` : key,
    useStrings: () => ({ locale: { value: 'en' } }),
}));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: http.reload },
    usePage: () => ({ url: '/projects/01masq29yvsb1qvmd7xppdyj2v', props: {} }),
    Link: { template: '<a><slot /></a>' },
}));

const field = (over: object) => ({
    name: 'title',
    kind: 'text',
    label: 'Title',
    value: 'Check',
    required: true,
    options: [],
    by: null,
    options_by: {},
    source: null,
    ...over,
});
const step = (over: Partial<Proposed>): Proposed => ({
    action: 'create_task',
    title: 'Create a task',
    name: 'Check',
    makes: null,
    fields: [field({})] as Proposed['fields'],
    message: null,
    note: null,
    ...over,
});
const answer = (steps: Proposed[], over: object = {}) => ({
    ok: true,
    data: {
        request: 'r1',
        outcome: 'proposal',
        message: null,
        link: null,
        more: false,
        steps,
        ...over,
    },
});
const slot = { template: '<div><slot /></div>' };

async function ask(reply: unknown) {
    http.requestJson.mockResolvedValueOnce(reply);
    const page = mount(AssistantDialog, {
        attachTo: document.body,
        global: {
            mocks: {
                $t: (key: string, args?: object) =>
                    args ? `${key} ${JSON.stringify(args)}` : key,
            },
            stubs: {
                Dialog: slot,
                DialogContent: slot,
                DialogHeader: slot,
                DialogTitle: slot,
                DialogDescription: slot,
            },
        },
    });
    await page.find('textarea[name="command"]').setValue('a ticket');
    await page.findAll('form').at(-1)?.trigger('submit');
    await flushPromises();

    return page;
}

const confirm = async (page: Awaited<ReturnType<typeof ask>>) => {
    await page.find('form').trigger('submit');
    await flushPromises();
};
const done = (id: string) => ({
    ok: true,
    data: { id, text: `made ${id}`, url: `/x/${id}` },
});

describe('the assistant (S-1861 to S-1863)', () => {
    beforeEach(() => {
        vi.resetAllMocks();
        forgetAssistant();
        assistantOpen.value = true;
        Element.prototype.scrollIntoView = vi.fn();
    });

    it('sends the text and the place, and changes nothing before it is confirmed', async () => {
        const page = await ask(answer([step({})]));
        expect(http.requestJson.mock.calls[0][2]).toEqual({
            command: 'a ticket',
            page: { project: '01masq29yvsb1qvmd7xppdyj2v' },
        });
        expect(http.requestJson).toHaveBeenCalledTimes(1);
        await page.find('input[name="title"]').setValue('Check it');
        http.requestJson.mockResolvedValueOnce(done('t1'));
        await confirm(page);
        expect(http.requestJson.mock.calls[1][2]).toEqual({
            action: 'create_task',
            values: { title: 'Check it' },
        });
        expect(page.find('[data-test="assistant-done"]').text()).toBe(
            'made t1',
        );
        expect(http.decideAi).toHaveBeenCalledExactlyOnceWith('r1', true);
        expect(http.reload).toHaveBeenCalledOnce();
        expect(page.find('[data-test="assistant-confirm"]').exists()).toBe(
            false,
        );
    });

    it('does several in order, with the ids of what was made', async () => {
        const page = await ask(
            answer([
                step({ action: 'create_company', makes: 'company' }),
                step({
                    action: 'create_project',
                    fields: [
                        field({
                            name: 'company_id',
                            kind: 'choice',
                            value: '@0',
                            options: [{ value: '@0', text: 'New' }],
                        }),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        http.requestJson
            .mockResolvedValueOnce(done('c1'))
            .mockResolvedValueOnce(done('p1'));
        await confirm(page);
        expect(http.requestJson.mock.calls[2][2]).toEqual({
            action: 'create_project',
            values: { company_id: 'c1' },
        });
    });

    it('keeps what was refused open, lets what hangs on it wait, and does not repeat what was done', async () => {
        const page = await ask(
            answer([
                step({ name: 'Ticket' }),
                step({
                    action: 'create_company',
                    name: 'Novi',
                    fields: [field({ name: 'name' })] as Proposed['fields'],
                }),
                step({
                    action: 'create_project',
                    fields: [
                        field({
                            name: 'company_id',
                            kind: 'choice',
                            value: '@1',
                            options: [{ value: '@1', text: 'New' }],
                        }),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        http.requestJson
            .mockResolvedValueOnce(done('t1'))
            .mockResolvedValueOnce({
                ok: false,
                message: 'Taken',
                field: 'name',
                errors: { name: 'Taken' },
            });
        await confirm(page);
        expect(page.text()).toContain('Taken');
        expect(page.find('[data-test="assistant-failed"]').text()).toBe(
            'command_window:step_waits {"name":"Novi"}',
        );
        http.requestJson
            .mockResolvedValueOnce(done('c1'))
            .mockResolvedValueOnce(done('p1'));
        await confirm(page);
        expect(
            http.requestJson.mock.calls
                .slice(1)
                .map(([, , body]) => body.action),
        ).toEqual([
            'create_task',
            'create_company',
            'create_company',
            'create_project',
        ]);
        expect(http.decideAi).toHaveBeenCalledExactlyOnceWith('r1', true);
    });

    it('leaves out what the person does not want', async () => {
        const page = await ask(
            answer([step({ name: 'One' }), step({ name: 'Two' })]),
        );
        await page.findAll('[data-test="assistant-skip"]')[0].trigger('click');
        http.requestJson.mockResolvedValueOnce(done('t2'));
        await confirm(page);
        expect(http.requestJson).toHaveBeenCalledTimes(2);
    });

    it('says that a proposal was discarded, once, also when the next thing is typed', async () => {
        const page = await ask(answer([step({})]));
        await page.find('[data-test="assistant-discard"]').trigger('click');
        expect(http.decideAi).toHaveBeenCalledExactlyOnceWith('r1', false);
        http.requestJson.mockResolvedValueOnce(
            answer([], { outcome: 'cannot', message: 'No' }),
        );
        assistantText.value = 'next';
        await page.findAll('form').at(-1)?.trigger('submit');
        await flushPromises();
        expect(http.decideAi).toHaveBeenCalledOnce();
        expect(
            page.findAll('[data-test="assistant-message"]').at(-1)?.text(),
        ).toBe('No');
    });

    it('keeps the text when it could not be read', async () => {
        const page = await ask({ ok: false, message: 'Off' });
        expect(assistantText.value).toBe('a ticket');
        expect(page.text()).toContain('Off');
    });

    it('asks for a choice instead of making it', async () => {
        const page = await ask(
            answer([
                step({
                    fields: [
                        field({
                            name: 'project',
                            kind: 'choice',
                            value: null,
                            options: [
                                { value: 'a', text: 'A' },
                                { value: 'b', text: 'B' },
                            ],
                        }),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        const choice = page.find<HTMLSelectElement>('select[name="project"]');
        expect(choice.element.value).toBe('');
        expect(choice.attributes('required')).toBeDefined();
    });

    it('reads hours as people write them', async () => {
        const page = await ask(
            answer([
                step({
                    fields: [
                        field({
                            name: 'minutes',
                            kind: 'duration',
                            value: '90',
                        }),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        const hours = page.find<HTMLInputElement>('input[name="minutes"]');
        expect(hours.element.value).toBe('1:30');
        hours.element.value = '2,5';
        await hours.trigger('change');
        http.requestJson.mockResolvedValueOnce(done('b1'));
        await confirm(page);
        expect(http.requestJson.mock.calls[1][2].values).toEqual({
            minutes: '150',
        });
    });
});

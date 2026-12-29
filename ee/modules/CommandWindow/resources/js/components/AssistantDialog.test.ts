// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    assistantDocument,
    assistantOpen,
    assistantText,
    forgetAssistant,
    handedFile,
    handedSettings,
} from '@/lib/assistant';
import type { Proposed } from '../talk';
import AssistantDialog from './AssistantDialog.vue';

const http = vi.hoisted(() => ({
    requestJson: vi.fn(),
    decideAi: vi.fn(),
    reload: vi.fn(),
    post: vi.fn(),
    visit: vi.fn(),
    offer: null as unknown,
}));
// What documents can be for is asked when the dialog opens.
vi.mock('@/lib/requestJson', () => ({
    requestJson: (method: string, ...more: unknown[]) =>
        method === 'GET'
            ? Promise.resolve(http.offer)
            : http.requestJson(method, ...more),
}));
vi.mock('@/lib/ai', () => ({ decideAi: http.decideAi }));
vi.mock('@/i18n/strings', () => ({
    t: (key: string, args?: object) =>
        args ? `${key} ${JSON.stringify(args)}` : key,
    useStrings: () => ({ locale: { value: 'en' } }),
}));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: http.reload, post: http.post, visit: http.visit },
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
    page: null,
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
// Several dialogs would share one talk.
enableAutoUnmount(afterEach);
const slot = { template: '<div><slot /></div>' };

const dialog = () =>
    mount(AssistantDialog, {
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

async function ask(reply: unknown) {
    http.requestJson.mockResolvedValueOnce(reply);
    const page = dialog();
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
        http.offer = { ok: false, message: null };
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

    const project = field({
        name: 'project',
        kind: 'choice',
        value: null,
        options: [
            { value: 'a', text: 'A' },
            { value: 'b', text: 'B' },
        ],
    });
    const person = field({
        name: 'assignee_id',
        kind: 'choice',
        value: null,
        required: false,
        by: 'project',
        options_by: {
            a: [{ value: 'emir', text: 'Emir' }],
            b: [{ value: 'selma', text: 'Selma' }],
        },
        chosen_by: { a: 'emir' },
        note_by: { b: 'Nobody is called Emir' },
    });

    it('chooses the person who was named together with the project', async () => {
        const page = await ask(
            answer([step({ fields: [project, person] as Proposed['fields'] })]),
        );
        const who = page.find<HTMLSelectElement>('select[name="assignee_id"]');
        expect(who.element.value).toBe('');
        await page.find('select[name="project"]').setValue('b');
        // Where nobody is called so, nobody is chosen, and that is said.
        expect(who.element.value).toBe('');
        expect(page.text()).toContain('Nobody is called Emir');
        await page.find('select[name="project"]').setValue('a');
        expect(who.element.value).toBe('emir');
        expect(page.text()).not.toContain('Nobody is called Emir');
        http.requestJson.mockResolvedValueOnce(done('t1'));
        await confirm(page);
        expect(http.requestJson.mock.calls[1][2].values).toEqual({
            project: 'a',
            assignee_id: 'emir',
        });
    });

    it('takes the link to a step back when that step is taken after all', async () => {
        const page = await ask(
            answer([
                step({ action: 'create_project', name: 'New' }),
                step({
                    fields: [
                        {
                            ...project,
                            value: '@0',
                            options: [
                                { value: '@0', text: 'New' },
                                ...project.options!,
                            ],
                        },
                    ] as Proposed['fields'],
                }),
            ]),
        );
        const which = page.find<HTMLSelectElement>('select[name="project"]');
        expect(which.element.value).toBe('@0');
        const skip = page.find('[data-test="assistant-skip"]');
        await skip.trigger('click');
        expect(which.element.value).toBe('');
        await skip.trigger('click');
        expect(which.element.value).toBe('@0');
    });

    it('has the person chosen at once where the project is clear, and leaves alone what the person takes out', async () => {
        const page = await ask(
            answer([
                step({
                    fields: [
                        { ...project, value: 'a' },
                        person,
                    ] as Proposed['fields'],
                }),
            ]),
        );
        const who = page.find<HTMLSelectElement>('select[name="assignee_id"]');
        expect(who.element.value).toBe('emir');
        await who.setValue('');
        page.unmount();
        expect(
            dialog().find<HTMLSelectElement>('select[name="assignee_id"]')
                .element.value,
        ).toBe('');
    });

    it('does not choose the only one that is left where the server chose none', async () => {
        const page = await ask(
            answer([
                step({
                    fields: [
                        { ...project, options: [{ value: 'a', text: 'A' }] },
                    ] as Proposed['fields'],
                }),
            ]),
        );
        expect(
            page.find<HTMLSelectElement>('select[name="project"]').element
                .value,
        ).toBe('');
    });

    it('keeps what is typed while it waits, and the open forms until others take their place', async () => {
        const page = await ask(answer([step({})]));
        await page.find('input[name="title"]').setValue('Corrected');
        const next = async (reply: unknown, meanwhile = '') => {
            let answered: (value: unknown) => void = () => {};
            http.requestJson.mockReturnValueOnce(
                new Promise((resolve) => (answered = resolve)),
            );
            assistantText.value = 'next';
            await page.findAll('form').at(-1)?.trigger('submit');

            if (meanwhile) {
                assistantText.value = meanwhile;
            }

            answered(reply);
            await flushPromises();
        };
        await next({ ok: false, message: 'Too many' });
        const title = () => page.find<HTMLInputElement>('input[name="title"]');
        expect(title().element.value).toBe('Corrected');
        await next(answer([], { outcome: 'cannot', message: 'No' }));
        expect(title().element.value).toBe('Corrected');
        expect(http.decideAi).not.toHaveBeenCalled();

        await next(answer([step({})], { request: 'r2' }), 'a third thing');
        expect(assistantText.value).toBe('a third thing');
        expect(http.decideAi).toHaveBeenCalledExactlyOnceWith('r1', false);
        expect(page.findAll('[data-test="assistant-discarded"]')).toHaveLength(
            1,
        );
    });

    it('does not call it failed when no answer came, and says what helps when the session is over', async () => {
        const page = await ask(answer([step({})]));
        const failed = async (reply: object) => {
            http.requestJson.mockResolvedValueOnce({
                ok: false,
                message: null,
                ...reply,
            });
            await confirm(page);

            return page.find('[data-test="assistant-failed"]').text();
        };
        expect(await failed({})).toBe('command_window:unknown');
        expect(await failed({ status: 201 })).toBe('command_window:unknown');
        expect(await failed({ status: 504 })).toBe('command_window:unknown');
        expect(await failed({ status: 500 })).toBe('command_window:failed');
        expect(await failed({ status: 401 })).toBe('core:errors.401.message');
        expect(await failed({ status: 403 })).toBe(
            'command_window:not_allowed',
        );
        expect(await failed({ status: 404 })).toBe('command_window:gone');
        expect(await failed({ status: 419 })).toBe('core:errors.419.message');
        expect(await failed({ status: 429 })).toBe('core:errors.429.message');
    });

    it('goes to the field that was refused', async () => {
        const page = await ask(answer([step({})]));
        http.requestJson.mockResolvedValueOnce({
            ok: false,
            status: 422,
            message: 'Taken',
            errors: { title: 'Taken' },
        });
        await confirm(page);
        expect(document.activeElement).toBe(
            page.find('input[name="title"]').element,
        );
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

    it('never sends digits it could not read as hours, which would be minutes', async () => {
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
        hours.element.value = '000090';
        await hours.trigger('change');
        http.requestJson.mockResolvedValueOnce(done('b1'));
        await confirm(page);
        expect(http.requestJson.mock.calls[1][2].values).toEqual({
            minutes: '000090 h',
        });
    });
});

/** Chooses a file; what the server read of it is the answer. */
async function give(read: object | string, name = 'contract.pdf') {
    http.requestJson.mockResolvedValueOnce(
        typeof read === 'string'
            ? { ok: false, message: read }
            : {
                  ok: true,
                  data: { kind: 'text', cut: false, url: null, ...read },
              },
    );
    const page = dialog();
    await flushPromises();
    const input = page.find('[data-test="assistant-file"]');
    const file = new File(['x'], name);
    Object.defineProperty(input.element, 'files', { value: [file] });
    await input.trigger('change');
    await flushPromises();

    return { page, file };
}

describe('a document (S-1864)', () => {
    beforeEach(() => {
        vi.resetAllMocks();
        forgetAssistant();
        assistantOpen.value = true;
        Element.prototype.scrollIntoView = vi.fn();
        http.offer = {
            ok: true,
            data: {
                provider: 'Model B',
                pictures: 'Model C',
                words: false,
                purposes: [
                    { value: 'customer', text: 'New customer' },
                    { value: 'expense', text: 'Expense' },
                ],
            },
        };
    });

    it('is not offered where the company does not allow it', async () => {
        http.offer = {
            ok: true,
            data: {
                provider: null,
                pictures: null,
                words: false,
                purposes: [],
            },
        };
        const page = dialog();
        await flushPromises();
        expect(page.find('[data-test="assistant-give"]').exists()).toBe(false);
    });

    it('shows the text and the provider, and sends only what the person leaves in it', async () => {
        const { page, file } = await give({ text: 'Novi Kupac\nSecret' });
        expect(
            (http.requestJson.mock.calls[0][2] as FormData).get('file'),
        ).toEqual(file);
        expect(page.find('[data-test="assistant-provider"]').text()).toContain(
            'Model B',
        );
        expect(page.find('textarea[name="words"]').exists()).toBe(false);
        expect(http.requestJson).toHaveBeenCalledTimes(1);

        await page.find('select[name="purpose"]').setValue('customer');
        await page.find('textarea[name="text"]').setValue('Novi Kupac');
        http.requestJson.mockResolvedValueOnce(
            answer([
                step({
                    fields: [
                        field({ source: 'Novi Kupac' }),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        await page.find('[data-test="assistant-document"]').trigger('submit');
        await flushPromises();
        expect(http.requestJson.mock.calls[1][2]).toEqual({
            text: 'Novi Kupac',
            purpose: 'customer',
            page: { project: '01masq29yvsb1qvmd7xppdyj2v' },
        });
        expect(page.find('[data-test="assistant-source"]').text()).toContain(
            'Novi Kupac',
        );
        expect(assistantDocument.value).toBeNull();
        expect(page.find('input[name="keep"]').exists()).toBe(false);
    });

    it('stays when it was refused, and says why it cannot be read', async () => {
        const { page } = await give({ text: 'Novi Kupac' });
        await page.find('select[name="purpose"]').setValue('customer');
        http.requestJson.mockResolvedValueOnce({ ok: false, message: 'Busy' });
        await page.find('[data-test="assistant-document"]').trigger('submit');
        await flushPromises();
        expect(page.find('[data-test="assistant-document"]').text()).toContain(
            'Busy',
        );
        expect(
            page.find<HTMLTextAreaElement>('textarea[name="text"]').element
                .value,
        ).toBe('Novi Kupac');
        await page
            .find('[data-test="assistant-document-discard"]')
            .trigger('click');
        expect(page.find('textarea[name="command"]').exists()).toBe(true);

        forgetAssistant();
        page.unmount();
        const locked = await give('Locked');
        expect(locked.page.text()).toContain('Locked');
        expect(locked.page.find('[data-test="assistant-fill"]').exists()).toBe(
            false,
        );
    });

    it('reads the same file again when it is given again, also dropped', async () => {
        const { page, file } = await give('No connection');
        expect(page.text()).toContain('No connection');
        http.requestJson.mockResolvedValueOnce({
            ok: true,
            data: { kind: 'text', text: 'Read now', cut: false, url: null },
        });
        await page
            .find('[data-test="assistant-dialog"]')
            .trigger('drop', { dataTransfer: { files: [file] } });
        await flushPromises();
        expect(http.requestJson).toHaveBeenCalledTimes(2);
        expect(
            page.find<HTMLTextAreaElement>('textarea[name="text"]').element
                .value,
        ).toBe('Read now');
    });

    it('stays when nothing was made of it, so that a photo need not be paid for again', async () => {
        const { page } = await give({ text: 'Novi Kupac' });
        await page.find('select[name="purpose"]').setValue('customer');
        http.requestJson.mockResolvedValueOnce(
            answer([], { outcome: 'no_match', message: 'Not found' }),
        );
        await page.find('[data-test="assistant-document"]').trigger('submit');
        await flushPromises();
        expect(page.text()).toContain('Not found');
        expect(assistantDocument.value).not.toBeNull();
    });

    it('keeps the file as the receipt of an expense, unless the person says no', async () => {
        const run = async (keep: boolean, name: string) => {
            forgetAssistant();
            http.requestJson.mockReset();
            const { page, file } = await give({ text: 'Taxi' }, name);
            await page.find('select[name="purpose"]').setValue('expense');
            http.requestJson.mockResolvedValueOnce(
                answer([step({ action: 'enter_expense' })]),
            );
            await page
                .find('[data-test="assistant-document"]')
                .trigger('submit');
            await flushPromises();

            if (!keep) {
                await page.find('input[name="keep"]').setValue(false);
            }

            http.requestJson.mockResolvedValueOnce(done('e1'));
            await confirm(page);
            page.unmount();

            return { sent: http.requestJson.mock.calls[2][2], file };
        };
        const { sent, file } = await run(true, 'taxi.pdf');
        expect((sent as FormData).get('document')).toEqual(file);
        expect(JSON.parse(String((sent as FormData).get('values')))).toEqual({
            title: 'Check',
        });
        expect((await run(false, 'taxi.pdf')).sent).not.toBeInstanceOf(
            FormData,
        );
        // A text is no receipt.
        expect((await run(true, 'taxi.txt')).sent).not.toBeInstanceOf(FormData);
    });

    it('hands an e-invoice and a list of customers to where they are taken in', async () => {
        const invoice = await give(
            { kind: 'exact', text: 'E-invoice 7', url: '/incoming-invoices' },
            'invoice.xml',
        );
        expect(invoice.page.find('textarea[name="text"]').exists()).toBe(false);
        await invoice.page
            .find('[data-test="assistant-take"]')
            .trigger('click');
        expect(http.post.mock.calls[0].slice(0, 2)).toEqual([
            '/incoming-invoices',
            { file: invoice.file },
        ]);

        invoice.page.unmount();
        forgetAssistant();
        assistantOpen.value = true;
        const list = await give(
            { kind: 'table', text: 'Name', url: '/crm/companies' },
            'list.csv',
        );
        await list.page.find('[data-test="assistant-list"]').trigger('click');
        expect(http.visit).toHaveBeenCalledWith('/crm/companies');
        expect(handedFile.value).toEqual(list.file);
        expect(assistantOpen.value).toBe(false);
    });

    it('sends a photo only when asked, and what was read goes on as a text (S-1866)', async () => {
        URL.createObjectURL = vi.fn(() => 'blob:x');
        URL.revokeObjectURL = vi.fn();
        const { page, file } = await give(
            { kind: 'picture', text: '' },
            'taxi.jpg',
        );
        expect(page.find('[data-test="assistant-picture"]').text()).toContain(
            'Model C',
        );
        expect(page.find('textarea[name="text"]').exists()).toBe(false);
        expect(http.requestJson).toHaveBeenCalledTimes(1);

        http.requestJson.mockResolvedValueOnce({
            ok: true,
            data: { request: 'p1', text: 'Taxi 25,50', cut: false },
        });
        await page.find('[data-test="assistant-look"]').trigger('click');
        await flushPromises();
        expect(
            (http.requestJson.mock.calls[1][2] as FormData).get('file'),
        ).toEqual(file);
        // Closed and opened again there is still something to compare with.
        page.unmount();
        const again = dialog();
        await flushPromises();
        expect(again.find('img').attributes('src')).toBe('blob:x');
        await again.find('select[name="purpose"]').setValue('expense');
        http.requestJson.mockResolvedValueOnce(
            answer([step({ action: 'enter_expense' })]),
        );
        await again.find('[data-test="assistant-document"]').trigger('submit');
        await flushPromises();
        expect(http.requestJson.mock.calls[2][2]).toMatchObject({
            text: 'Taxi 25,50',
            purpose: 'expense',
        });
        expect(http.decideAi).toHaveBeenCalledWith('p1', true);
        expect(again.find('input[name="keep"]').exists()).toBe(true);
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:x');
    });

    it('fills the settings page with the data of the own company and saves nothing itself (S-1865)', async () => {
        const change = (name: string, kept: string, said: string) =>
            field({
                name,
                kind: 'choice',
                value: kept,
                source: said,
                options: [
                    { value: kept, text: kept },
                    { value: said, text: said },
                ],
            });
        const page = await ask(
            answer([
                step({
                    action: 'set_up_seller',
                    page: '/admin/settings',
                    fields: [
                        change('invoices.legal_name', 'Old', 'New'),
                        change('invoices.iban', 'A', 'B'),
                    ] as Proposed['fields'],
                }),
            ]),
        );
        await page.find('[data-test="assistant-take-all"]').trigger('click');
        expect(page.find('[data-test="assistant-take-all"]').exists()).toBe(
            false,
        );
        await confirm(page);
        expect(http.requestJson).toHaveBeenCalledTimes(1);
        expect(handedSettings.value).toEqual({
            'invoices.legal_name': 'New',
            'invoices.iban': 'B',
        });
        expect(http.visit).toHaveBeenCalledWith('/admin/settings');
        expect(assistantOpen.value).toBe(false);
        expect(dialog().find('[data-test="assistant-done"]').text()).toBe(
            'command_window:document.handed',
        );
    });
});

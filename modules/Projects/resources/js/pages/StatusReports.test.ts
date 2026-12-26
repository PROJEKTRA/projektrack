/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import StatusReports from './StatusReports.vue';

const router = vi.hoisted(() => ({
    post: vi.fn(),
    delete: vi.fn(),
}));
/** What the form would have sent: the data after the page's transform. */
const sent = vi.hoisted(
    () =>
        [] as {
            method: string;
            url: string;
            data: Record<string, unknown>;
        }[],
);

/** The call for a suggestion and the word to the log; what a save does is set by the test. */
const ai = vi.hoisted(() => ({
    requestJson: vi.fn(),
    decideAi: vi.fn(),
    saved: { ok: false },
}));
vi.mock('@/lib/requestJson', () => ({ requestJson: ai.requestJson }));
vi.mock('@/lib/ai', () => ({ decideAi: ai.decideAi }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router,
        Head: { template: '<i />' },
        Link: { props: ['href'], template: '<a><slot /></a>' },
        useForm: (values: Record<string, unknown>) => {
            let defaults = { ...values };
            let shape = (data: Record<string, unknown>) => data;
            const send =
                (method: string) =>
                (url: string, options?: { onSuccess?: () => void }) => {
                    const data = Object.fromEntries(
                        Object.keys(values).map((key) => [key, form[key]]),
                    );
                    sent.push({ method, url, data: shape(data) });

                    if (ai.saved.ok) {
                        options?.onSuccess?.();
                    }
                };
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                processing: false,
                defaults: (next: Record<string, unknown>) => {
                    defaults = { ...next };
                },
                reset: () => Object.assign(form, defaults),
                clearErrors: () => undefined,
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                post: send('post'),
                put: send('put'),
            });

            return form;
        },
    };
});

/** The hours as they are given, to read the figure of each line. */
vi.mock('@/lib/hours', () => ({ formatHours: (m: number) => `H${m}` }));
vi.mock('@/i18n/strings', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    t: (id: string, args?: Record<string, unknown>) =>
        args ? `${id}|${JSON.stringify(args)}` : id,
}));

const figures = {
    as_of: '2026-12-01T10:00:00Z',
    health: 'green' as const,
    booked_minutes: 90,
    approved_minutes: 60,
    planned_minutes: 600,
    budget_minutes: null,
    milestones: [
        { name: 'Go-live', due_date: '2026-12-15', status: 'open' as const },
        {
            name: 'Kick-off',
            due_date: '2026-11-02',
            status: 'reached' as const,
        },
    ],
};

function report(
    id: string,
    version: number,
    status: 'draft' | 'approved',
    period = ['2026-11-01', '2026-11-30'],
    truncated = false,
) {
    return {
        id,
        period_from: period[0],
        period_to: period[1],
        version,
        health: 'green' as const,
        highlights: 'Done',
        risks: null,
        next_steps: '',
        status,
        approved_at: status === 'approved' ? '2026-12-01T10:00:00Z' : null,
        approved_by: status === 'approved' ? 'u1' : null,
        created_by: 'u1',
        mails_sent: 0,
        mails_failed: 0,
        last_sent_at: null as string | null,
        figures: { ...figures, milestones_truncated: truncated },
    };
}

/** A report, whose figures may hold the hours of the period (older ones lack them). */
type Shown = Omit<ReturnType<typeof report>, 'figures'> & {
    figures: ReturnType<typeof report>['figures'] & {
        period_booked_minutes?: number;
        period_approved_minutes?: number;
        open_entries?: number;
        booked_to_end_minutes?: number;
        late_entries?: number;
        late_minutes?: number;
    };
};

function show(
    reports: Shown[],
    can: {
        manage: boolean;
        approve: boolean;
        send?: boolean;
        budget?: boolean;
    } = {
        manage: true,
        approve: true,
    },
    contacts: string[] = [],
    withAi = false,
) {
    return mount(StatusReports, {
        props: {
            project: { id: 'p1', name: 'Alpha', number: 'P-1' },
            can: { send: false, budget: true, ...can },
            reports,
            contacts,
            ai: withAi,
        },
        global: {
            mocks: {
                $t: (key: string, args?: Record<string, unknown>) =>
                    args ? `${key}|${JSON.stringify(args)}` : key,
            },
            // The dialog shows its fields; the real ones are used.
            stubs: {
                FormDialog: {
                    name: 'FormDialog',
                    props: ['open'],
                    emits: ['submit', 'update:open'],
                    template:
                        '<form data-test="dialog" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
}

const has = (w: ReturnType<typeof show>, test: string) =>
    w.find(`[data-test="${test}"]`).exists();

describe('status reports page', () => {
    beforeEach(() => {
        router.post.mockReset();
        router.delete.mockReset();
        sent.length = 0;
        ai.requestJson.mockReset();
        ai.decideAi.mockReset();
        ai.saved.ok = false;
    });

    it('gives the link back to the project a touch target of 40 px, as the buttons have', () => {
        const w = show([report('a', 1, 'approved')]);

        expect(w.find('[data-test="back"]').classes()).toContain(
            'pointer-coarse:min-h-10',
        );
    });

    it('offers no change on an approved report', () => {
        const w = show([report('a', 1, 'approved')]);

        for (const action of ['edit', 'delete', 'approve']) {
            expect(has(w, `${action}-a`)).toBe(false);
        }
    });

    it('offers a draft the actions the rights allow', () => {
        const all = show([report('d', 1, 'draft')]);

        for (const action of ['edit', 'delete', 'approve']) {
            expect(has(all, `${action}-d`)).toBe(true);
        }

        const author = show([report('d', 1, 'draft')], {
            manage: true,
            approve: false,
        });
        expect(has(author, 'edit-d')).toBe(true);
        expect(has(author, 'delete-d')).toBe(true);
        expect(has(author, 'approve-d')).toBe(false);

        const approver = show([report('d', 1, 'draft')], {
            manage: false,
            approve: true,
        });
        expect(has(approver, 'edit-d')).toBe(false);
        expect(has(approver, 'delete-d')).toBe(false);
        expect(has(approver, 'approve-d')).toBe(true);
        expect(has(approver, 'new-report')).toBe(false);
    });

    it('offers the PDF of an approved report only, also to a reader', () => {
        const w = show(
            [report('v2', 2, 'draft'), report('v1', 1, 'approved')],
            { manage: false, approve: false },
        );

        expect(has(w, 'pdf-v1')).toBe(true);
        expect(has(w, 'pdf-v2')).toBe(false);
        expect(w.find('[data-test="pdf-v1"]').attributes('href')).toContain(
            '/projects/p1/status-reports/v1/pdf',
        );
    });

    it('offers a new version only on the latest approved version of a period', () => {
        const later = show([
            report('v2', 2, 'approved'),
            report('v1', 1, 'approved'),
        ]);
        expect(has(later, 'version-v2')).toBe(true);
        expect(has(later, 'version-v1')).toBe(false);

        const open = show([
            report('v2', 2, 'draft'),
            report('v1', 1, 'approved'),
        ]);
        expect(has(open, 'version-v1')).toBe(false);
        expect(has(open, 'version-v2')).toBe(false);

        const other = show([
            report('b', 1, 'approved', ['2026-12-01', '2026-12-31']),
            report('a', 1, 'approved'),
        ]);
        expect(has(other, 'version-a')).toBe(true);
        expect(has(other, 'version-b')).toBe(true);

        const reader = show([report('a', 1, 'approved')], {
            manage: false,
            approve: true,
        });
        expect(has(reader, 'version-a')).toBe(false);
    });

    it('shows the empty state with the primary action', () => {
        const w = show([]);

        expect(w.find('[data-slot="empty-state"]').exists()).toBe(true);
        expect(
            w
                .find('[data-slot="empty-state"] [data-test="new-report"]')
                .exists(),
        ).toBe(true);
        expect(w.find('[data-test="report-list"]').exists()).toBe(false);

        const reader = show([], { manage: false, approve: false });
        expect(reader.find('[data-slot="empty-state"]').exists()).toBe(true);
        expect(has(reader, 'new-report')).toBe(false);
    });

    it('shows the texts that are filled, and the figures', () => {
        const w = show([report('a', 1, 'approved')]);

        expect(w.find('[data-test="highlights-a"]').text()).toBe('Done');
        expect(has(w, 'risks-a')).toBe(false);
        expect(has(w, 'next_steps-a')).toBe(false);
        expect(w.findAll('[data-test="milestone-a"]')).toHaveLength(2);
        expect(w.find('[data-test="figures-note-a"]').text()).toContain(
            'projects:reports.figures_sealed',
        );
    });

    it('asks before it approves and sends nothing when refused', async () => {
        router.post.mockClear();
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const w = show([report('d', 1, 'draft')]);

        await w.find('[data-test="approve-d"]').trigger('click');
        expect(confirm).toHaveBeenCalledOnce();
        expect(router.post).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        await w.find('[data-test="approve-d"]').trigger('click');
        expect(router.post).toHaveBeenCalledOnce();
        confirm.mockRestore();
    });

    it('asks before it deletes a draft and deletes only that one', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const w = show([
            report('d', 1, 'draft'),
            report('e', 1, 'draft', ['2026-10-01', '2026-10-31']),
        ]);

        await w.find('[data-test="delete-d"]').trigger('click');
        expect(confirm).toHaveBeenCalledOnce();
        expect(router.delete).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        await w.find('[data-test="delete-d"]').trigger('click');
        expect(router.delete).toHaveBeenCalledOnce();
        expect(router.delete.mock.calls[0][0]).toBe(
            '/projects/p1/status-reports/d',
        );
        expect(router.post).not.toHaveBeenCalled();
        confirm.mockRestore();
    });

    it('posts a new version to the version route of that report', async () => {
        const w = show([
            report('a', 1, 'approved'),
            report('b', 1, 'approved', ['2026-10-01', '2026-10-31']),
        ]);

        await w.find('[data-test="version-b"]').trigger('click');
        expect(router.post).toHaveBeenCalledOnce();
        expect(router.post.mock.calls[0][0]).toBe(
            '/projects/p1/status-reports/b/versions',
        );
    });

    it('shows the refusal of the server on the card it belongs to', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        router.post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onError: (e: Record<string, string>) => void },
            ) => options.onError({ report: 'Sealed already.' }),
        );
        const w = show([
            report('d', 1, 'draft'),
            report('e', 1, 'draft', ['2026-10-01', '2026-10-31']),
        ]);

        await w.find('[data-test="approve-d"]').trigger('click');
        expect(w.find('[data-test="report-d"]').text()).toContain(
            'Sealed already.',
        );
        expect(w.find('[data-test="report-e"]').text()).not.toContain(
            'Sealed already.',
        );
        confirm.mockRestore();
    });

    it('sends no health when the project list decides, on a new report', async () => {
        const w = show([report('a', 1, 'approved')]);

        await w.find('[data-test="new-report"]').trigger('click');
        expect(
            (w.find('select[name="health"]').element as HTMLSelectElement)
                .value,
        ).toBe('');
        await w.find('input[name="period_from"]').setValue('2026-12-01');
        await w.find('input[name="period_to"]').setValue('2026-12-31');
        await w.find('[data-test="dialog"]').trigger('submit');

        expect(sent).toHaveLength(1);
        expect(sent[0].method).toBe('post');
        expect(sent[0].url).toBe('/projects/p1/status-reports');
        expect(sent[0].data).toMatchObject({
            period_from: '2026-12-01',
            period_to: '2026-12-31',
            health: null,
        });

        await w.find('select[name="health"]').setValue('amber');
        await w.find('[data-test="dialog"]').trigger('submit');
        expect(sent[1].data.health).toBe('amber');
    });

    it('offers no automatic health to a person who may not see the budget', async () => {
        const w = show([], { manage: true, approve: true, budget: false });
        await w.find('[data-test="new-report"]').trigger('click');
        const values = w
            .findAll('select[name="health"] option')
            .map((o) => o.attributes('value'));
        expect(values).toEqual(['green', 'amber', 'red']);
    });

    it('sends health and texts but no period when a draft is edited', async () => {
        const w = show([report('d', 1, 'draft')]);

        await w.find('[data-test="edit-d"]').trigger('click');
        expect(w.find('input[name="period_from"]').exists()).toBe(false);
        expect(w.find('option[value=""]').exists()).toBe(false);
        await w.find('select[name="health"]').setValue('red');
        await w.find('[data-test="dialog"]').trigger('submit');

        expect(sent).toHaveLength(1);
        expect(sent[0].method).toBe('put');
        expect(sent[0].url).toBe('/projects/p1/status-reports/d');
        expect(sent[0].data).toEqual({
            health: 'red',
            highlights: 'Done',
            risks: '',
            next_steps: '',
        });
    });

    it('says when more milestones exist than are shown', () => {
        const cut = show([report('a', 1, 'approved', undefined, true)]);
        expect(has(cut, 'milestones-truncated-a')).toBe(true);

        const whole = show([report('a', 1, 'approved')]);
        expect(has(whole, 'milestones-truncated-a')).toBe(false);
    });

    it('shows the hours of the period beside the totals to date', () => {
        const base = report('a', 1, 'approved');
        const w = show([
            {
                ...base,
                figures: {
                    ...base.figures,
                    period_booked_minutes: 135,
                    period_approved_minutes: 0,
                },
            },
        ]);

        // Zero hours in the period is a figure, not a missing one.
        expect(has(w, 'period-booked-a')).toBe(true);
        expect(has(w, 'period-approved-a')).toBe(true);
        const text = w.find('[data-test="figures-a"]').text();
        expect(text).toContain('projects:reports.booked_total');
        expect(text).toContain('projects:reports.approved_total');
        expect(text).toContain('projects:reports.booked_period');
        expect(text).toContain('projects:reports.approved_period');
    });

    it('shows no lines for the period when an older report lacks the figures', () => {
        const w = show([report('a', 1, 'approved')]);

        expect(has(w, 'period-booked-a')).toBe(false);
        expect(has(w, 'period-approved-a')).toBe(false);
        const text = w.find('[data-test="figures-a"]').text();
        expect(text).not.toContain('projects:reports.booked_period');
        expect(text).not.toContain('projects:reports.approved_period');
        // The totals to date stay.
        expect(text).toContain('projects:reports.booked_total');
        expect(text).toContain('projects:reports.approved_total');
    });

    it('puts each figure in its own line, the zero of the period too', () => {
        const base = report('a', 1, 'approved');
        const withPeriod = (booked: number, approved: number) =>
            show([
                {
                    ...base,
                    figures: {
                        ...base.figures,
                        booked_minutes: 9000,
                        approved_minutes: 8000,
                        period_booked_minutes: booked,
                        period_approved_minutes: approved,
                    },
                },
            ]);
        const line = (w: ReturnType<typeof show>, key: string) =>
            w.find(`[data-test="${key}-a"]`).text();

        const some = withPeriod(135, 0);
        expect(line(some, 'period-booked')).toContain('"booked":"H135"');
        expect(line(some, 'period-approved')).toContain('"booked":"H0"');
        // The other way round: a zero in the booked line is shown, too.
        const other = withPeriod(0, 135);
        expect(line(other, 'period-booked')).toContain('"booked":"H0"');
        expect(line(other, 'period-approved')).toContain('"booked":"H135"');
        expect(line(other, 'period-booked')).not.toContain('H9000');
        expect(line(other, 'period-approved')).not.toContain('H8000');
        // The totals up to the report date keep their own figures.
        const totals = line(other, 'figures');
        expect(totals).toContain('"booked":"H9000"');
        expect(totals).toContain('"booked":"H8000"');
    });

    it('offers to send an approved report only to whoever may send', () => {
        const reports = [report('d', 2, 'draft'), report('a', 1, 'approved')];
        const may = show(reports, {
            manage: false,
            approve: false,
            send: true,
        });

        expect(has(may, 'send-a')).toBe(true);
        expect(has(may, 'send-d')).toBe(false);
        expect(
            has(show(reports, { manage: true, approve: true }), 'send-a'),
        ).toBe(false);
    });

    it('sends the chosen addresses and the note to the send route of that report', async () => {
        const w = show(
            [
                report('a', 1, 'approved'),
                report('b', 1, 'approved', ['2026-10-01', '2026-10-31']),
            ],
            { manage: false, approve: false, send: true },
            ['anna@x.test', 'bruno@x.test'],
        );

        await w.find('[data-test="send-b"]').trigger('click');
        // Nobody is chosen: nothing to confirm.
        expect(has(w, 'send-confirm')).toBe(false);
        await w.find('[data-test="contact-bruno@x.test"]').setValue(true);
        await w.find('textarea[name="note"]').setValue('Please read.');
        // The confirmation names the address the PDF goes to.
        const confirmation = w.find('[data-test="send-confirm"]').text();
        expect(confirmation).toContain('projects:reports.send_confirm');
        expect(confirmation).toContain('bruno@x.test');
        expect(confirmation).not.toContain('anna@x.test');
        await w.findAll('[data-test="dialog"]')[1].trigger('submit');

        expect(sent).toEqual([
            {
                method: 'post',
                url: '/projects/p1/status-reports/b/send',
                data: { recipients: ['bruno@x.test'], note: 'Please read.' },
            },
        ]);
    });

    it('says so when the customer has no contact with an address, and takes at most five', async () => {
        const none = show([report('a', 1, 'approved')], {
            manage: false,
            approve: false,
            send: true,
        });
        await none.find('[data-test="send-a"]').trigger('click');
        expect(has(none, 'send-none')).toBe(true);
        expect(none.find('input[type="checkbox"]').exists()).toBe(false);

        const many = show(
            [report('a', 1, 'approved')],
            { manage: false, approve: false, send: true },
            Array.from({ length: 6 }, (_, i) => `c${i}@x.test`),
        );
        await many.find('[data-test="send-a"]').trigger('click');

        for (let i = 0; i < 5; i++) {
            await many
                .find(`[data-test="contact-c${i}@x.test"]`)
                .setValue(true);
        }

        const sixth = many.find('[data-test="contact-c5@x.test"]')
            .element as HTMLInputElement;
        const first = many.find('[data-test="contact-c0@x.test"]')
            .element as HTMLInputElement;
        expect(sixth.disabled).toBe(true);
        // One that is chosen can be taken back.
        expect(first.disabled).toBe(false);
    });

    it('says how an approved report was mailed, with an icon and words for what failed', () => {
        const sent = {
            ...report('a', 1, 'approved'),
            mails_sent: 3,
            mails_failed: 2,
            last_sent_at: '2026-12-12T09:30:00Z',
        };
        const w = show([
            sent,
            report('b', 1, 'approved', ['2026-10-01', '2026-10-31']),
        ]);

        const line = w.find('[data-test="mails-sent-a"]').text();
        expect(line).toContain('projects:reports.mails_sent');
        expect(line).toContain('"count":3');
        // The failed mails have their own line, with words and an icon, not a colour alone.
        const failed = w.find('[data-test="mails-failed-a"]');
        expect(failed.text()).toContain('"count":2');
        expect(failed.find('svg').exists()).toBe(true);
        // A report that was not mailed shows nothing.
        expect(has(w, 'mails-b')).toBe(false);

        const onlyFailed = show([
            { ...sent, mails_sent: 0, last_sent_at: null },
        ]);
        expect(has(onlyFailed, 'mails-sent-a')).toBe(false);
        expect(has(onlyFailed, 'mails-failed-a')).toBe(true);
        const clean = show([{ ...sent, mails_failed: 0 }]);
        expect(has(clean, 'mails-failed-a')).toBe(false);
    });

    it('tells a draft that has entries not approved yet, with an icon, and says so when approving', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const base = report('d', 1, 'draft');
        const w = show([
            { ...base, figures: { ...base.figures, open_entries: 3 } },
        ]);

        const note = w.find('[data-test="open-entries-d"]');
        expect(note.exists()).toBe(true);
        expect(note.text()).toContain('projects:reports.open_entries');
        // An icon beside the words, never colour alone.
        expect(note.find('svg').exists()).toBe(true);

        await w.find('[data-test="approve-d"]').trigger('click');
        expect(confirm).toHaveBeenCalledOnce();
        const question = String(confirm.mock.calls[0][0]);
        expect(question).toContain('projects:reports.confirm_approve_open');
        expect(question).toContain('"count":3');
        confirm.mockRestore();
    });

    it('says what was added to and taken from older entries late, and since when changes are known (S-1848)', () => {
        const draft = report('d', 1, 'draft');
        const note = (more: Record<string, unknown>) =>
            show([
                { ...draft, figures: { ...draft.figures, ...more } } as never,
            ]).find('[data-test="late-changes-d"]');

        const both = note({ late_added_minutes: 120, late_taken_minutes: 0 });
        expect(both.text()).toContain('projects:reports.late_changes');
        expect(both.text()).toContain('H120');
        expect(both.text()).not.toContain('late_known_from');
        expect(note({ late_known_from: '2026-07-02' }).text()).toContain(
            'projects:reports.late_known_from',
        );
        expect(
            note({
                late_added_minutes: 0,
                late_taken_minutes: 0,
                late_known_from: null,
            }).exists(),
        ).toBe(false);
    });

    it('shows the hours up to the end of the period and a note with an icon for late entries on a draft only (BL-119)', () => {
        const draft = report('d', 1, 'draft');
        const w = show([
            {
                ...draft,
                figures: {
                    ...draft.figures,
                    booked_to_end_minutes: 165,
                    late_entries: 3,
                    late_minutes: 40,
                },
            },
        ]);

        expect(w.find('[data-test="booked-to-end-d"]').text()).toContain(
            'H165',
        );
        const note = w.find('[data-test="late-entries-d"]');
        expect(note.text()).toContain('projects:reports.late_entries');
        expect(note.text()).toContain('"count":3');
        expect(note.text()).toContain('H40');
        expect(note.find('svg').exists()).toBe(true);

        // Sealed figures have neither, and no late entries means no note.
        const sealed = show([report('a', 1, 'approved')]);
        expect(has(sealed, 'booked-to-end-a')).toBe(false);
        expect(has(sealed, 'late-entries-a')).toBe(false);
        const none = show([
            {
                ...draft,
                figures: {
                    ...draft.figures,
                    booked_to_end_minutes: 10,
                    late_entries: 0,
                    late_minutes: 0,
                },
            },
        ]);
        expect(has(none, 'booked-to-end-d')).toBe(true);
        expect(has(none, 'late-entries-d')).toBe(false);
    });

    it('says that corrections net the late minutes to zero or below instead of showing no or negative hours, and always names the entry date it counts by', () => {
        const draft = report('d', 1, 'draft');
        const note = (late_entries: number, late_minutes: number) =>
            show([
                {
                    ...draft,
                    figures: { ...draft.figures, late_entries, late_minutes },
                },
            ]).find('[data-test="late-entries-d"]');

        for (const minutes of [-10, 0]) {
            const net = note(2, minutes);
            expect(net.text()).toContain('projects:reports.late_entries_net|');
            expect(net.text()).toContain('"count":2');
            expect(net.text()).not.toContain('projects:reports.late_entries|');
            expect(net.text()).not.toContain('H-');
            expect(net.text()).toContain('projects:reports.late_entries_hint');
        }
        const plain = note(1, 25);
        expect(plain.text()).toContain('projects:reports.late_entries|');
        expect(plain.text()).not.toContain('late_entries_net');
        expect(plain.text()).toContain('projects:reports.late_entries_hint');
    });

    it('shows no note and the plain question when nothing is open, or the figure is missing', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const base = report('d', 1, 'draft');

        for (const figures of [
            { ...base.figures, open_entries: 0 },
            { ...base.figures },
        ]) {
            confirm.mockClear();
            const w = show([{ ...base, figures }]);
            expect(has(w, 'open-entries-d')).toBe(false);
            await w.find('[data-test="approve-d"]').trigger('click');
            const question = String(confirm.mock.calls[0][0]);
            expect(question).toContain('projects:reports.confirm_approve|');
            expect(question).not.toContain('confirm_approve_open');
        }
        confirm.mockRestore();
    });

    describe('suggestion of text by AI', () => {
        const suggestion = {
            request: 'rq1',
            highlights: 'AI highlights',
            risks: 'AI risks',
            next_steps: 'AI next steps',
        };
        const textOf = (w: ReturnType<typeof show>, name: string) =>
            (w.find(`textarea[name="${name}"]`).element as HTMLTextAreaElement)
                .value;
        /** A draft with text in highlights only, edited with AI on. */
        async function editing(withAi = true) {
            const w = show(
                [report('d', 1, 'draft')],
                { manage: true, approve: true },
                [],
                withAi,
            );
            await w.find('[data-test="edit-d"]').trigger('click');

            return w;
        }

        it('offers the button only when AI is available and a draft is edited', async () => {
            expect(has(await editing(true), 'suggest')).toBe(true);
            expect(has(await editing(false), 'suggest')).toBe(false);

            // A new report has no id to ask for.
            const w = show(
                [report('a', 1, 'approved')],
                { manage: true, approve: true },
                [],
                true,
            );
            await w.find('[data-test="new-report"]').trigger('click');
            expect(has(w, 'suggest')).toBe(false);
        });

        it('says that only empty fields are filled, and that the text is a suggestion to review', async () => {
            ai.requestJson.mockResolvedValue({ ok: true, data: suggestion });
            const w = await editing();

            expect(w.text()).toContain('projects:reports.ai.only_empty');
            expect(has(w, 'suggest-note')).toBe(false);
            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() => expect(has(w, 'suggest-note')).toBe(true));
            expect(w.find('[data-test="suggest-note"]').text()).toContain(
                'projects:reports.ai.note',
            );
            expect(w.find('[data-test="suggest"]').find('svg').exists()).toBe(
                true,
            );
        });

        it('fills the empty fields only and keeps what was written', async () => {
            ai.requestJson.mockResolvedValue({ ok: true, data: suggestion });
            const w = await editing();

            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() => expect(textOf(w, 'risks')).toBe('AI risks'));

            expect(textOf(w, 'highlights')).toBe('Done');
            expect(textOf(w, 'next_steps')).toBe('AI next steps');
            expect(ai.requestJson).toHaveBeenCalledWith(
                'POST',
                '/projects/p1/status-reports/d/suggest',
                {},
            );
            // Nothing is saved by the call.
            expect(sent).toHaveLength(0);
            expect(router.post).not.toHaveBeenCalled();
        });

        it('asks nothing when all three fields have text, and says so', async () => {
            const w = await editing();

            await w.find('textarea[name="risks"]').setValue('Mine');
            await w.find('textarea[name="next_steps"]').setValue('Mine too');
            await w.find('[data-test="suggest"]').trigger('click');

            expect(ai.requestJson).not.toHaveBeenCalled();
            expect(w.find('[data-test="suggest-error"]').text()).toContain(
                'projects:reports.ai.full',
            );
        });

        it('shows the refusal of the server, or a fallback, and fills nothing', async () => {
            ai.requestJson.mockResolvedValueOnce({
                ok: false,
                message: 'AI is off.',
            });
            const w = await editing();

            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() =>
                expect(w.find('[data-test="suggest-error"]').text()).toBe(
                    'AI is off.',
                ),
            );
            expect(textOf(w, 'risks')).toBe('');

            ai.requestJson.mockResolvedValueOnce({ ok: false, message: null });
            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() =>
                expect(w.find('[data-test="suggest-error"]').text()).toContain(
                    'projects:reports.ai.failed',
                ),
            );
            expect(has(w, 'suggest-note')).toBe(false);
            expect(ai.decideAi).not.toHaveBeenCalled();
        });

        it('tells the log that the suggestion was taken when the text is saved', async () => {
            ai.requestJson.mockResolvedValue({ ok: true, data: suggestion });
            ai.saved.ok = true;
            const w = await editing();

            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() => expect(has(w, 'suggest-note')).toBe(true));
            await w.find('[data-test="dialog"]').trigger('submit');

            expect(sent).toHaveLength(1);
            expect(sent[0].data).toMatchObject({
                highlights: 'Done',
                risks: 'AI risks',
                next_steps: 'AI next steps',
            });
            expect(ai.decideAi).toHaveBeenCalledOnce();
            expect(ai.decideAi).toHaveBeenCalledWith('rq1', true);
        });

        it('tells the log about every suggestion in the fields when the text is saved', async () => {
            ai.requestJson
                .mockResolvedValueOnce({ ok: true, data: suggestion })
                .mockResolvedValueOnce({
                    ok: true,
                    data: {
                        ...suggestion,
                        request: 'rq2',
                        risks: 'Second risks',
                    },
                });
            ai.saved.ok = true;
            const w = await editing();

            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() => expect(textOf(w, 'risks')).toBe('AI risks'));
            await w.find('textarea[name="risks"]').setValue('');
            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() =>
                expect(textOf(w, 'risks')).toBe('Second risks'),
            );
            // Nothing is told before the person decides.
            expect(ai.decideAi).not.toHaveBeenCalled();
            await w.find('[data-test="dialog"]').trigger('submit');

            expect(ai.decideAi.mock.calls).toEqual([
                ['rq1', true],
                ['rq2', true],
            ]);
        });

        it('tells the log that the suggestion was not taken when the dialog is left without saving', async () => {
            ai.requestJson.mockResolvedValue({ ok: true, data: suggestion });
            const w = await editing();

            await w.find('[data-test="suggest"]').trigger('click');
            await vi.waitFor(() => expect(has(w, 'suggest-note')).toBe(true));
            w.findComponent({ name: 'FormDialog' }).vm.$emit(
                'update:open',
                false,
            );
            await vi.waitFor(() =>
                expect(ai.decideAi).toHaveBeenCalledWith('rq1', false),
            );

            expect(ai.decideAi).toHaveBeenCalledOnce();
            expect(sent).toHaveLength(0);
        });
    });

    it('says when older reports are not shown', () => {
        const many = (count: number) =>
            Array.from({ length: count }, (_, i) =>
                report(`r${i}`, 1, 'approved'),
            );

        expect(has(show(many(200)), 'reports-capped')).toBe(true);
        expect(has(show(many(199)), 'reports-capped')).toBe(false);
        // Mounts 400 cards: more than the default 5 s on a busy machine.
    }, 30_000);
});

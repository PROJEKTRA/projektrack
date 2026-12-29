// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.

import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import type { RequestRow } from '../types';
import RequestTable from './RequestTable.vue';

const posted = vi.hoisted(() => [] as string[]);

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post: (url: string) => posted.push(url) },
}));

const row = (id: string, assignee: string | null): RequestRow => ({
    id,
    number: `R-${id}`,
    subject: `Subject ${id}`,
    company: 'Demo d.o.o.',
    requester: 'Lena',
    public_status: 'received',
    arrived_at: '2027-02-15T09:00:00+00:00',
    type: null,
    priority: 'high',
    task: {
        id: `t${id}`,
        key: 'SUP-1',
        status: 'To do',
        assignee,
        project_id: 'p',
    },
});
const show = (take: boolean) =>
    mount(RequestTable, {
        attachTo: document.body,
        props: {
            rows: [row('1', 'Emir'), row('2', null), row('3', null)],
            caption: 'New',
            address: { queue: 'new' },
            take,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
const press = (key: string) =>
    (document.activeElement ?? document.body).dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true }),
    );
const here = () => document.activeElement?.textContent;

beforeEach(() => {
    posted.length = 0;
    document.body.innerHTML = '';
});

it('walks through the rows by key and takes the one that is free (S-1897)', () => {
    const table = show(true);
    press('j');
    expect(here()).toBe('Subject 1');
    // Somebody has this one.
    press('t');
    expect(posted).toEqual([]);
    press('j');
    press('t');
    expect(here()).toBe('Subject 2');
    expect(posted).toHaveLength(1);
    expect(posted[0]).toContain('/requests/2/take');
    press('j');
    press('j');
    expect(here()).toBe('Subject 3');
    press('k');
    expect(here()).toBe('Subject 2');
    expect(document.activeElement?.getAttribute('href')).toContain('queue=new');
    table.unmount();
});

it('offers nothing to take to who does not work on requests', () => {
    const table = show(false);
    expect(table.findAll('[data-test="take"]')).toHaveLength(0);
    press('j');
    press('j');
    press('t');
    expect(posted).toEqual([]);
    table.unmount();
});

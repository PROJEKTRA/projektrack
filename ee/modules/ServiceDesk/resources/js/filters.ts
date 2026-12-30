/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { t } from '@/i18n/strings';
import type { Choices } from './types';

type Option = { value: string; text: string };

/** What requests can be narrowed down by, the same for a queue and for the list. */
export function filterFields(
    choices: Choices,
    everybody: boolean,
): { name: string; label: string; options: Option[] }[] {
    const any = { value: '', text: t('servicedesk:filter.any') };
    const named = (list: { id: string; name: string }[]): Option[] => [
        any,
        ...list.map((x) => ({ value: x.id, text: x.name })),
    ];
    const priority = (key: string) => t(`work:priority.${key}`);
    const status = (key: string) => t(`servicedesk:portal.status.${key}`);

    return [
        {
            name: 'company_id',
            label: t('servicedesk:field.company'),
            options: named(choices.companies),
        },
        {
            name: 'request_type_id',
            label: t('servicedesk:field.kind'),
            options: named(choices.kinds),
        },
        {
            name: 'priority',
            label: t('servicedesk:field.priority'),
            options: [
                any,
                {
                    value: 'highest,high',
                    text: `${priority('highest')}, ${priority('high')}`,
                },
                ...choices.priorities.map((p) => ({
                    value: p,
                    text: priority(p),
                })),
            ],
        },
        {
            name: 'status',
            label: t('servicedesk:field.status'),
            options: [
                any,
                {
                    value: 'received,in_work,waiting',
                    text: t('servicedesk:queue.open'),
                },
                ...['received', 'in_work', 'waiting', 'solved'].map((s) => ({
                    value: s,
                    text: status(s),
                })),
            ],
        },
        {
            name: 'channel',
            label: t('servicedesk:field.channel'),
            options: [
                any,
                ...choices.channels.map((c) => ({
                    value: c,
                    text: t(`servicedesk:channel.${c}`),
                })),
            ],
        },
        {
            name: 'project_id',
            label: t('servicedesk:field.project'),
            options: named(choices.projects),
        },
        {
            name: 'assignee',
            label: t('servicedesk:field.assignee'),
            options: [
                any,
                {
                    value: 'me',
                    text: t(`servicedesk:filter.${everybody ? 'me' : 'mine'}`),
                },
                { value: 'none', text: t('servicedesk:filter.nobody') },
                ...choices.people.map((p) => ({ value: p.id, text: p.name })),
            ],
        },
    ];
}

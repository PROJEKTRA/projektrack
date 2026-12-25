/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { nextTick, ref, watch } from 'vue';
import { t } from '@/i18n/strings';
import { keep, stored } from '@/lib/storage';
import { readView } from './board';
import type { Row } from './types';

function names(raw: string | null): string[] {
    try {
        const given: unknown = JSON.parse(raw ?? '[]');

        return Array.isArray(given)
            ? given.filter((n): n is string => typeof n === 'string')
            : [];
    } catch {
        return [];
    }
}

/**
 * A person's own display of one board (BL-097): until they choose one, the
 * team's. The folded columns are kept apart, so that folding one does not end
 * following the team.
 */
export function useBoardDisplay(
    id: string,
    team: () => string,
    /** What a saved view asks for; the person's own display is left as it is. */
    asked: string | null = null,
) {
    const VIEW = `board.view.${id}`;
    const FOLDED = `board.folded.${id}`;
    const view = ref(readView(asked ?? stored(VIEW) ?? team()));
    const collapsed = ref(names(stored(FOLDED)));

    watch(view, (now) => {
        if (asked === null) {
            keep(VIEW, JSON.stringify(now));
        }
    });

    function collapse(name: string): void {
        collapsed.value = collapsed.value.includes(name)
            ? collapsed.value.filter((n) => n !== name)
            : [...collapsed.value, name];
        keep(FOLDED, JSON.stringify(collapsed.value));
    }

    async function follow(): Promise<void> {
        view.value = readView(team());
        await nextTick();

        if (asked !== null) {
            return;
        }

        try {
            localStorage.removeItem(VIEW);
        } catch {
            // Nothing was stored.
        }
    }

    return {
        view,
        follow,
        collapse,
        folded: (name: string) => collapsed.value.includes(name),
    };
}

/** Columns of the task list a person has put away, kept on this device. */
export function useListColumns() {
    const KEY = 'tasks.hidden';
    const hidden = ref(names(stored(KEY)));

    function show(column: string, on: boolean): void {
        hidden.value = hidden.value.filter((c) => c !== column);

        if (!on) {
            hidden.value.push(column);
        }

        keep(KEY, JSON.stringify(hidden.value));
    }

    return { hidden, show };
}

/** The heading a row stands under when the rows are sorted by the given key; "" for none. */
export function groupOf(sort: string | undefined, r: Row): string {
    if (sort === 'status') {
        return t(`work:filter.${r.category}`);
    }

    if (sort === 'priority') {
        return t(`work:priority.${r.priority}`);
    }

    if (sort === 'project') {
        return r.project;
    }

    return sort === 'assignee'
        ? (r.assignee?.name ?? t('work:filter.nobody'))
        : '';
}

/** What tells two such headings apart: two projects or two people may share a name. */
export function groupKey(sort: string | undefined, r: Row): string {
    if (sort === 'project') {
        return r.project_id;
    }

    return sort === 'assignee' ? (r.assignee?.id ?? '') : groupOf(sort, r);
}

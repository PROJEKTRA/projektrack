/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { t } from '@/i18n/strings';
import { statusIn } from './board';
import type { Column, Row } from './types';

/**
 * A card dropped on a board: its column, its row and its place go to the
 * server in one request, which does all of it or none (BL-099). Nothing moves
 * on the page before the server has answered, so a refusal leaves the card
 * where it was and only says why.
 */
export function dropCard(
    card: Row,
    column: Column,
    before: Row | null,
    change: Record<string, string | null> | null,
    may: { move: boolean; rank: boolean },
): void {
    const sideways = !column.statuses.includes(card.column);
    const status = sideways ? statusIn(card, column) : null;

    if (sideways && !may.move) {
        return;
    }

    if (sideways && !status) {
        toast.error(t('work:errors.no_way'));

        return;
    }

    const body = {
        ...(status ? { status } : {}),
        ...(change ? { ...change, version: card.version } : {}),
        ...(before && may.rank ? { before: before.id } : {}),
    };

    if (Object.keys(body).length === 0) {
        return;
    }

    router.post(IssueController.drop.url(card.id), body, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) =>
            toast.error(Object.values(errors)[0] ?? t('work:errors.no_way')),
        onHttpException: (response) => {
            if (response.status === 403) {
                toast.error(t('work:errors.no_drop'));

                return false;
            }
        },
    });
}

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import PrivacyController from '@/actions/Modules/Timesheets/Http/PrivacyController';
import UtilizationController from '@/actions/Modules/Timesheets/Http/UtilizationController';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMonth, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

/** S-2036: utilization of departments over twelve months; too few people are never shown. */
type Cell = {
    month: string;
    state: 'known' | 'few' | 'nothing';
    available_minutes?: number | null;
    customer_minutes?: number;
    customer_open_minutes?: number;
    utilization_percent?: number | null;
    points?: number | null;
};
type Row = {
    department: { id: string; name: string } | null;
    target_percent: number | null;
    people: { id: string; name: string }[];
    months: Cell[];
};

const props = defineProps<{
    step: 'own' | 'teams' | 'people';
    least: number;
    months: { month: string; open: boolean; locked: boolean }[];
    rows: Row[];
    canAim: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('timesheets:utilization.title'),
                href: UtilizationController.index(),
            },
            {
                title: t('timesheets:teams.title'),
                href: UtilizationController.teams(),
            },
        ],
    }),
});

const nobody = (rows: Row[]) =>
    rows.every((row) => row.months.every((cell) => cell.state === 'nothing'));
const name = (row: Row) =>
    row.department?.name ?? t('timesheets:teams.company');

function text(cell: Cell): string {
    if (cell.state !== 'known') {
        return t(`timesheets:teams.${cell.state}`);
    }

    return cell.utilization_percent == null
        ? t('timesheets:utilization.not_known')
        : t('timesheets:utilization.percent', {
              percent: formatPlain(cell.utilization_percent),
          });
}

/** How far a month is from the target, in words and never by a colour alone. */
function distance(cell: Cell): string | null {
    if (cell.points == null) {
        return null;
    }

    return cell.points === 0
        ? t('timesheets:teams.on_target')
        : t(`timesheets:teams.${cell.points < 0 ? 'below' : 'above'}`, {
              points: Math.abs(cell.points),
          });
}

/** The two parts of the bar in percent of the available hours, the open one apart; the bar ends at 100. */
function bar(cell: Cell): { approved: number; open: number } {
    const available = cell.available_minutes ?? 0;
    if (cell.state !== 'known' || available <= 0) {
        return { approved: 0, open: 0 };
    }
    const part = (minutes: number) =>
        Math.min(100, Math.max(0, (minutes * 100) / available));
    const open = cell.customer_open_minutes ?? 0;
    const approved = part((cell.customer_minutes ?? 0) - open);

    return { approved, open: Math.min(100 - approved, part(open)) };
}

function aim(row: Row, event: Event): void {
    const value = (event.target as HTMLInputElement).value;
    router.put(
        UtilizationController.aim.url(),
        {
            department_id: row.department?.id ?? null,
            percent: value === '' ? null : Number(value),
        },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="$t('timesheets:teams.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('timesheets:teams.title')"
            :description="$t('timesheets:teams.description')"
        />
        <div class="flex flex-wrap gap-2">
            <Button as-child size="sm" variant="outline"
                ><Link :href="UtilizationController.index()">{{
                    $t('timesheets:teams.own')
                }}</Link></Button
            >
            <Button as-child size="sm" variant="outline"
                ><Link :href="PrivacyController.index()" data-test="privacy">{{
                    $t('timesheets:privacy.title')
                }}</Link></Button
            >
        </div>

        <p v-if="step === 'own'" class="text-sm" data-test="only-own">
            {{ $t('timesheets:teams.only_own') }}
        </p>
        <p
            v-else-if="rows.length === 0 || nobody(rows)"
            class="text-sm"
            data-test="empty"
        >
            {{ $t('timesheets:teams.empty') }}
        </p>
        <template v-else>
            <div
                class="relative overflow-x-auto rounded-lg border"
                tabindex="0"
                role="region"
                :aria-label="$t('timesheets:teams.title')"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('timesheets:teams.department') }}
                            </th>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('timesheets:teams.target') }}
                            </th>
                            <th
                                v-for="m in months"
                                :key="m.month"
                                scope="col"
                                class="min-w-28 p-3 text-start"
                            >
                                <bdi>{{ formatMonth(m.month) }}</bdi>
                                <Badge
                                    v-if="m.open"
                                    variant="outline"
                                    class="ms-1"
                                    data-test="open-month"
                                    >{{ $t('timesheets:teams.open') }}</Badge
                                >
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.department?.id ?? 'company'"
                            class="border-t align-top"
                            data-test="team-row"
                        >
                            <th scope="row" class="p-3 text-start font-medium">
                                <bdi>{{ name(row) }}</bdi>
                                <ul
                                    v-if="row.people.length > 0"
                                    class="mt-1 space-y-1 font-normal"
                                >
                                    <li v-for="p in row.people" :key="p.id">
                                        <Link
                                            class="underline underline-offset-4"
                                            :href="
                                                UtilizationController.index({
                                                    query: { user_id: p.id },
                                                })
                                            "
                                            ><bdi>{{ p.name }}</bdi></Link
                                        >
                                    </li>
                                </ul>
                            </th>
                            <td class="p-3">
                                <input
                                    v-if="canAim"
                                    type="number"
                                    min="1"
                                    max="100"
                                    class="h-9 w-20 rounded-md border bg-transparent px-2"
                                    :value="row.target_percent ?? ''"
                                    :aria-label="
                                        $t('timesheets:teams.target_of', {
                                            name: name(row),
                                        })
                                    "
                                    data-test="target"
                                    @change="aim(row, $event)"
                                />
                                <span v-else-if="row.target_percent !== null"
                                    ><bdi>{{
                                        $t('timesheets:utilization.percent', {
                                            percent: formatPlain(
                                                row.target_percent,
                                            ),
                                        })
                                    }}</bdi></span
                                >
                            </td>
                            <td
                                v-for="cell in row.months"
                                :key="cell.month"
                                class="space-y-1 p-3"
                                data-test="cell"
                            >
                                <span
                                    :class="{
                                        'text-muted-foreground':
                                            cell.state !== 'known',
                                        'font-medium': cell.state === 'known',
                                    }"
                                    ><bdi>{{ text(cell) }}</bdi></span
                                >
                                <template v-if="cell.state === 'known'">
                                    <span
                                        class="flex h-2 w-24 overflow-hidden rounded-sm bg-muted"
                                        aria-hidden="true"
                                    >
                                        <span
                                            class="h-full bg-[#257de0] dark:bg-[#338ced]"
                                            :style="{
                                                inlineSize: `${bar(cell).approved}%`,
                                            }"
                                        />
                                        <span
                                            class="h-full bg-[#f47230] dark:bg-[#e76624]"
                                            :style="{
                                                inlineSize: `${bar(cell).open}%`,
                                            }"
                                        />
                                    </span>
                                    <span
                                        v-if="distance(cell)"
                                        class="block text-xs text-muted-foreground"
                                        data-test="distance"
                                        >{{ distance(cell) }}</span
                                    >
                                    <span
                                        v-if="
                                            (cell.customer_open_minutes ?? 0) >
                                            0
                                        "
                                        class="block text-xs text-muted-foreground"
                                        data-test="not-approved"
                                        >{{
                                            $t(
                                                'timesheets:teams.not_approved',
                                                {
                                                    hours: formatHours(
                                                        cell.customer_open_minutes ??
                                                            0,
                                                    ),
                                                },
                                            )
                                        }}</span
                                    >
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="flex flex-wrap gap-4 text-sm text-muted-foreground">
                <span class="flex items-center gap-2"
                    ><span
                        class="size-3 rounded-sm bg-[#257de0] dark:bg-[#338ced]"
                        aria-hidden="true"
                    />{{ $t('timesheets:teams.approved_part') }}</span
                >
                <span class="flex items-center gap-2"
                    ><span
                        class="size-3 rounded-sm bg-[#f47230] dark:bg-[#e76624]"
                        aria-hidden="true"
                    />{{ $t('timesheets:teams.open_part') }}</span
                >
            </p>
            <p class="text-sm text-muted-foreground">
                {{ $t('timesheets:teams.how', { least: props.least }) }}
            </p>
        </template>
    </div>
</template>

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Download, ScrollText, ShieldAlert, ShieldCheck } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import { toast } from 'vue-sonner';
import AuditController from '@/actions/App/Http/Controllers/Admin/AuditController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { hasString, t } from '@/i18n/strings';
import { postDownload } from '@/lib/requestJson';

type Entry = {
    seq: number;
    occurred_at: string;
    actor: { type: string; id: string | null; name: string | null };
    action: string;
    subject: { type: string; id: string | null } | null;
};

type Filters = {
    from: string | null;
    to: string | null;
    actor: string | null;
    action: string | null;
};

const props = defineProps<{
    entries: {
        data: Entry[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    actions: string[];
    actors: { id: string; name: string }[];
    integrity: {
        intact: boolean;
        checked: number;
        broken_at_seq: number | null;
        verified_at: string;
    } | null;
    canExport: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:audit.page.title'),
                href: AuditController.index(),
            },
        ],
    }),
});

// Empty strings in the form, nothing in the address.
const form = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    actor: props.filters.actor ?? '',
    action: props.filters.action ?? '',
});
const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);
const checking = ref(false);

const query = computed(
    () =>
        Object.fromEntries(
            Object.entries(props.filters).filter(
                ([, value]) => value !== null && value !== '',
            ),
        ) as Record<string, string>,
);

const actorOptions = computed(() => [
    { value: '', text: t('core:audit.page.all_actors') },
    { value: 'system', text: t('core:audit.actor.system') },
    { value: 'guest', text: t('core:audit.actor.guest') },
    ...props.actors.map((a) => ({ value: a.id, text: a.name })),
]);
const actionOptions = computed(() => [
    { value: '', text: t('core:audit.page.all_actions') },
    ...props.actions
        .map((a) => ({ value: a, text: actionWords(a) }))
        .sort((a, b) => a.text.localeCompare(b.text)),
]);

/**
 * What happened, in words: the text of the whole key, or its area and what was done,
 * cut where both have a text (the longest area wins). A key without words stays as it is.
 */
function actionWords(key: string): string {
    if (hasString(`core:audit.action.${key}`)) {
        return t(`core:audit.action.${key}`);
    }

    for (let cut = key.length - 1; cut > 0; cut--) {
        const area = `core:audit.area.${key.slice(0, cut)}`;
        const did = `core:audit.did.${key.slice(cut + 1)}`;

        if (/[._]/.test(key[cut]) && hasString(area) && hasString(did)) {
            return t('core:audit.page.words', { area: t(area), did: t(did) });
        }
    }

    return key;
}

function apply(): void {
    router.get(
        AuditController.index.url(),
        Object.fromEntries(
            Object.entries(form).filter(([, value]) => value !== ''),
        ),
        { preserveScroll: true, preserveState: true },
    );
}

function reset(): void {
    Object.assign(form, { from: '', to: '', actor: '', action: '' });
    router.get(AuditController.index.url());
}

function checkNow(): void {
    checking.value = true;
    router.post(
        AuditController.verify.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => (checking.value = false),
        },
    );
}

const exporting = ref(false);

// A form post with the CSRF token, never a link (SEC-34).
async function download(format: 'csv' | 'xlsx'): Promise<void> {
    exporting.value = true;
    const ok = await postDownload(AuditController.export.url(), {
        ...query.value,
        format,
    });
    exporting.value = false;

    if (!ok) {
        toast.error(t('core:common.error_title'));
    }
}

const columns = [
    { key: 'time', label: t('core:audit.column.time') },
    { key: 'actor', label: t('core:audit.column.actor') },
    { key: 'action', label: t('core:audit.column.action') },
    { key: 'object', label: t('core:audit.column.object') },
];

// The id is long and only needed in full to copy: the label keeps its end, where ULIDs differ.
const ID_SHOWN = 8;

function shortId(id: string): string {
    return id.length > ID_SHOWN ? `…${id.slice(-ID_SHOWN)}` : id;
}

function subjectWords(type: string): string {
    const id = `core:audit.object.${type}`;

    return hasString(id) ? t(id) : type;
}

function subjectTitle(subject: NonNullable<Entry['subject']>): string {
    return subject.id ? `${subject.type} ${subject.id}` : subject.type;
}

function actorName(entry: Entry): string {
    if (entry.actor.type === 'system') {
        return t('core:audit.actor.system');
    }

    if (entry.actor.type === 'guest') {
        return t('core:audit.actor.guest');
    }

    return entry.actor.name ?? t('core:audit.actor.unknown');
}
</script>

<template>
    <Head :title="$t('core:audit.page.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('core:audit.page.title')"
                :description="$t('core:audit.page.description')"
            />
            <div class="flex flex-wrap gap-2">
                <template v-if="canExport">
                    <Button
                        variant="outline"
                        :disabled="exporting"
                        data-test="audit-export-csv"
                        @click="download('csv')"
                        ><Download class="size-4" aria-hidden="true" />{{
                            $t('core:audit.page.export_csv')
                        }}</Button
                    >
                    <Button
                        variant="outline"
                        :disabled="exporting"
                        data-test="audit-export-xlsx"
                        @click="download('xlsx')"
                        ><Download class="size-4" aria-hidden="true" />{{
                            $t('core:audit.page.export_xlsx')
                        }}</Button
                    >
                </template>
                <Button
                    :disabled="checking"
                    data-test="audit-check-now"
                    @click="checkNow"
                    >{{ $t('core:audit.page.check_now') }}</Button
                >
            </div>
        </div>

        <p
            class="flex items-center gap-2 text-sm tabular-nums"
            :class="
                integrity && !integrity.intact
                    ? 'text-destructive'
                    : 'text-muted-foreground'
            "
            role="status"
            data-test="audit-integrity"
        >
            <ShieldAlert
                v-if="integrity && !integrity.intact"
                class="size-4 shrink-0"
                aria-hidden="true"
            />
            <ShieldCheck v-else class="size-4 shrink-0" aria-hidden="true" />
            <span v-if="!integrity">{{
                $t('core:audit.page.never_checked')
            }}</span>
            <span v-else-if="integrity.intact">{{
                $t('core:audit.page.last_intact', {
                    date: formatDateTime(integrity.verified_at),
                    count: integrity.checked,
                })
            }}</span>
            <span v-else>{{
                $t('core:audit.page.last_broken', {
                    date: formatDateTime(integrity.verified_at),
                    seq: integrity.broken_at_seq ?? 0,
                })
            }}</span>
        </p>

        <form
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-[repeat(2,minmax(9.5rem,1fr))_repeat(2,minmax(0,1fr))_auto]"
            data-test="audit-filters"
            @submit.prevent="apply"
        >
            <TextField
                v-model="form.from"
                name="from"
                type="date"
                :label="$t('core:audit.page.from')"
                :errors="errors"
            />
            <TextField
                v-model="form.to"
                name="to"
                type="date"
                :label="$t('core:audit.page.to')"
                :errors="errors"
            />
            <SelectField
                v-model="form.actor"
                name="actor"
                :label="$t('core:audit.column.actor')"
                :options="actorOptions"
                :errors="errors"
            />
            <SelectField
                v-model="form.action"
                name="action"
                :label="$t('core:audit.column.action')"
                :options="actionOptions"
                :errors="errors"
            />
            <div class="flex items-end gap-2">
                <Button type="submit" variant="secondary">{{
                    $t('core:audit.page.filter')
                }}</Button>
                <Button
                    v-if="Object.keys(query).length > 0"
                    type="button"
                    variant="ghost"
                    @click="reset"
                    >{{ $t('core:audit.page.reset') }}</Button
                >
            </div>
        </form>

        <EmptyState
            v-if="entries.data.length === 0"
            :icon="ScrollText"
            :title="$t('core:audit.page.empty')"
        />
        <div
            v-else
            class="relative overflow-x-auto rounded-lg border scroll-shadow-x"
        >
            <table class="w-full text-sm" data-test="audit-entries">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in columns"
                            :key="c.key"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ c.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="e in entries.data"
                        :key="e.seq"
                        class="border-t align-top"
                    >
                        <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                            <bdi>{{ formatDateTime(e.occurred_at) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi
                                :class="
                                    e.actor.type === 'user'
                                        ? ''
                                        : 'text-muted-foreground'
                                "
                                >{{ actorName(e) }}</bdi
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi
                                v-if="actionWords(e.action) !== e.action"
                                class="block"
                                >{{ actionWords(e.action) }}</bdi
                            >
                            <code
                                dir="ltr"
                                class="font-mono text-xs whitespace-nowrap text-muted-foreground"
                                >{{ e.action }}</code
                            >
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">
                            <span
                                v-if="e.subject"
                                :title="subjectTitle(e.subject)"
                            >
                                <bdi>{{ subjectWords(e.subject.type) }}</bdi>
                                {{ ' ' }}
                                <code
                                    v-if="e.subject.id"
                                    dir="ltr"
                                    class="font-mono text-xs"
                                    >{{ shortId(e.subject.id) }}</code
                                >
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav
            v-if="entries.last_page > 1"
            class="flex flex-wrap items-center gap-3"
            :aria-label="$t('core:audit.page.title')"
        >
            <Button
                v-if="entries.prev_page_url"
                as-child
                variant="secondary"
                size="sm"
                ><Link :href="entries.prev_page_url" preserve-scroll>{{
                    $t('core:audit.page.previous')
                }}</Link></Button
            >
            <span class="text-sm text-muted-foreground tabular-nums">{{
                $t('core:audit.page.page_of', {
                    page: entries.current_page,
                    pages: entries.last_page,
                })
            }}</span>
            <Button
                v-if="entries.next_page_url"
                as-child
                variant="secondary"
                size="sm"
                ><Link :href="entries.next_page_url" preserve-scroll>{{
                    $t('core:audit.page.next')
                }}</Link></Button
            >
        </nav>
    </div>
</template>

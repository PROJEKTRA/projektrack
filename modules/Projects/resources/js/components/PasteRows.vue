<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ClipboardPaste } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { paste, paste_undo as pasteUndo } from '@/routes/projects/wbs';
import FormDialog from '@/components/FormDialog.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import {
    defaultMapping,
    FIELDS,
    MAX_ROWS,
    mappingProblem,
    parseTable,
    previewRows,
    requestRows,
} from '../pasteRows';
import type { Field } from '../pasteRows';
import type { ProjectDetails } from '../types';

/*
 * Rows copied out of a spreadsheet become work packages (BL-055): paste, say
 * what each column holds, check the preview, create. All rows or none; the
 * paste can be taken back as long as nothing hangs on the new packages.
 */
const props = defineProps<{ project: ProjectDetails }>();

const open = ref(false);
const text = ref('');
const header = ref(false);
const mapping = ref<Field[]>([]);
const busy = ref(false);
const failure = ref<string | null>(null);
const notice = ref<{
    id: string;
    count: number;
    state: 'done' | 'undone';
    failure: string | null;
} | null>(null);

const table = computed(() => parseTable(text.value));
const columns = computed(() => table.value[0]?.length ?? 0);
const codes = computed(() =>
    props.project.work_packages.map((p) => p.wbs_code),
);
const rows = computed(() =>
    previewRows(table.value, mapping.value, header.value, codes.value),
);
const byLine = computed(() => new Map(rows.value.map((r) => [r.line, r])));
const rowAt = (index: number) => byLine.value.get(index + 1);
const shown = computed(() => table.value.slice(0, MAX_ROWS + 1));
const wrong = computed(() => rows.value.filter((r) => r.error !== null).length);
const problem = computed(() =>
    rows.value.length > MAX_ROWS ? 'max' : mappingProblem(mapping.value),
);
const ready = computed(
    () => problem.value === null && rows.value.length > 0 && wrong.value === 0,
);

watch(
    columns,
    (count) => {
        mapping.value = defaultMapping(count);
    },
    { immediate: true },
);
watch(open, (shown) => {
    if (shown) {
        text.value = '';
        header.value = false;
        failure.value = null;
    }
});

async function create(): Promise<void> {
    if (!ready.value || busy.value) {
        return;
    }

    busy.value = true;
    failure.value = null;
    const result = await requestJson<{
        paste_id: string;
        packages: unknown[];
    }>('POST', paste.url(props.project.id), {
        rows: requestRows(rows.value),
    });
    busy.value = false;

    if (!result.ok) {
        failure.value = result.message ?? t('projects:paste.failed');

        return;
    }

    notice.value = {
        id: result.data.paste_id,
        count: result.data.packages.length,
        state: 'done',
        failure: null,
    };
    open.value = false;
    router.reload();
}

async function undo(): Promise<void> {
    const pasted = notice.value;

    if (!pasted || busy.value) {
        return;
    }

    busy.value = true;
    const result = await requestJson<{ removed: number }>(
        'POST',
        pasteUndo.url(props.project.id),
        { paste_id: pasted.id },
    );
    busy.value = false;

    if (!result.ok) {
        pasted.failure = result.message ?? t('projects:paste.failed');

        return;
    }

    notice.value = { ...pasted, state: 'undone', failure: null };
    router.reload();
}
</script>

<template>
    <Button
        size="sm"
        variant="secondary"
        data-test="paste-packages"
        @click="open = true"
    >
        <ClipboardPaste class="size-4" />
        {{ $t('projects:paste.open') }}
    </Button>
    <p
        v-if="notice"
        class="flex basis-full flex-wrap items-center gap-2 text-sm"
        role="status"
        data-test="paste-notice"
    >
        <template v-if="notice.state === 'done'">
            {{ $t('projects:paste.done', { count: notice.count }) }}
            <Button
                size="sm"
                variant="outline"
                :disabled="busy"
                data-test="paste-undo"
                @click="undo"
                >{{ $t('projects:paste.undo') }}</Button
            >
        </template>
        <template v-else>{{ $t('projects:paste.undone') }}</template>
        <span v-if="notice.failure" class="text-destructive" role="alert">{{
            notice.failure
        }}</span>
    </p>
    <FormDialog
        v-model:open="open"
        :title="$t('projects:paste.title')"
        :description="$t('projects:paste.description')"
        :save="$t('projects:paste.confirm', { count: rows.length })"
        :processing="busy || !ready"
        @submit="create"
    >
        <div class="grid min-w-0 gap-4 sm:col-span-2">
            <TextareaField
                v-model="text"
                name="paste_text"
                :label="$t('projects:paste.text')"
                :errors="{}"
                :rows="5"
            />
            <template v-if="table.length > 0">
                <label class="flex items-center gap-2 text-sm">
                    <input
                        v-model="header"
                        type="checkbox"
                        data-test="paste-header"
                    />
                    {{ $t('projects:paste.header') }}
                </label>
                <div class="max-h-80 overflow-auto rounded-lg border">
                    <table class="w-full text-sm" data-test="paste-preview">
                        <thead class="bg-muted/50">
                            <tr>
                                <th class="px-2 py-1 text-start font-medium">
                                    {{ $t('projects:paste.row') }}
                                </th>
                                <th
                                    v-for="(_, i) in mapping"
                                    :key="i"
                                    class="px-2 py-1 text-start font-medium"
                                >
                                    <select
                                        v-model="mapping[i]"
                                        :aria-label="
                                            $t('projects:paste.column', {
                                                number: i + 1,
                                            })
                                        "
                                        class="block h-8 w-full rounded-input border border-input bg-transparent px-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                                    >
                                        <option
                                            v-for="option in FIELDS"
                                            :key="option"
                                            :value="option"
                                        >
                                            {{
                                                $t(
                                                    `projects:paste.use.${option}`,
                                                )
                                            }}
                                        </option>
                                    </select>
                                </th>
                                <th class="px-2 py-1 text-start font-medium">
                                    {{ $t('projects:paste.result') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="(cells, index) in shown"
                                :key="index"
                                :class="
                                    header && index === 0
                                        ? 'text-muted-foreground'
                                        : ''
                                "
                            >
                                <td class="px-2 py-1 tabular-nums">
                                    {{ index + 1 }}
                                </td>
                                <td
                                    v-for="(cell, c) in cells"
                                    :key="c"
                                    class="px-2 py-1"
                                    :class="
                                        mapping[c] === 'skip'
                                            ? 'text-muted-foreground'
                                            : ''
                                    "
                                >
                                    <bdi>{{ cell }}</bdi>
                                </td>
                                <td class="px-2 py-1">
                                    <template v-if="!(header && index === 0)">
                                        <span
                                            v-if="rowAt(index)?.error"
                                            class="text-destructive"
                                            data-test="paste-error"
                                            >{{
                                                $t(
                                                    `projects:paste.error.${rowAt(index)?.error}`,
                                                )
                                            }}</span
                                        >
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >{{
                                                $t('projects:paste.status_ok')
                                            }}</span
                                        >
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p
                    v-if="problem === 'max'"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{
                        $t('projects:paste.rows_max', {
                            max: MAX_ROWS,
                            count: rows.length,
                        })
                    }}
                </p>
                <p
                    v-else-if="problem"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ $t(`projects:paste.need_${problem}`) }}
                </p>
                <p
                    v-else-if="wrong > 0"
                    class="text-sm text-destructive"
                    role="alert"
                    data-test="paste-summary"
                >
                    {{
                        $t('projects:paste.summary_bad', {
                            bad: wrong,
                            total: rows.length,
                        })
                    }}
                </p>
                <p v-else class="text-sm" data-test="paste-summary">
                    {{
                        $t('projects:paste.summary_ok', { total: rows.length })
                    }}
                </p>
            </template>
            <p v-if="failure" class="text-sm text-destructive" role="alert">
                {{ failure }}
            </p>
        </div>
    </FormDialog>
</template>

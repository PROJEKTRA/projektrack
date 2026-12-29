<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import CompanyImportController from '@/actions/Modules/Crm/Http/CompanyImportController';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import { formatPlain } from '@/i18n/formats';
import { t, useStrings } from '@/i18n/strings';
import { handedFile } from '@/lib/assistant';
import { countryName } from '@/lib/countries';
import type { CompanyFormMeta } from '../types';

/** What the server says about the file before anything of it is saved. */
interface Check {
    rows: number;
    new: number;
    double: number;
    failed: number;
    /** New rows per tax status, and those whose status the file does not say. */
    tax_statuses: Record<string, number>;
    tax_assumed: number;
    columns: string[];
    mapping: Record<string, number>;
    items: {
        row: number;
        status: 'new' | 'double' | 'error';
        name: string;
        city: string;
        country_code: string;
        tax_status: string;
        messages: string[];
    }[];
}

const props = defineProps<{ meta: CompanyFormMeta }>();
const open = defineModel<boolean>('open', { required: true });
const { locale } = useStrings();

const contact = ['first_name', 'last_name', 'email', 'phone'];
const required = ['name', 'line1', 'city'];
const fields = computed(() => [
    ...['name', 'legal_name', 'line1', 'line2', 'postal_code', 'city'],
    ...['region', 'country_code', 'vat_id', 'tax_number', 'tax_status'],
    ...['kind', 'document_locale', 'currency', 'payment_days'],
    ...['einvoice_format', 'leitweg_id', 'delivery_channel'],
    ...(props.meta.can.contacts ? contact : []),
]);

const upload = useForm<{ file: File | null; preview: boolean }>({
    file: null,
    preview: true,
});
const errors = computed(
    () => upload.errors as Record<string, string | undefined>,
);
/** The headings of the file; null until the first check. */
const columns = ref<string[] | null>(null);
const mapping = ref<Record<string, string>>({});
const showColumns = ref(false);
const checked = ref<Check | null>(null);
const results = useTemplateRef<HTMLElement>('results');

const missing = computed(() => required.filter((f) => !mapping.value[f]));
const ready = computed(
    () => missing.value.length === 0 && (checked.value?.new ?? 0) > 0,
);
const cut = computed(
    () =>
        checked.value !== null &&
        checked.value.items.length <
            checked.value.new + checked.value.double + checked.value.failed,
);
const columnOptions = computed(() => [
    { value: '', text: t('crm:import.no_column') },
    ...(columns.value ?? []).map((text, i) => ({
        value: String(i),
        text: `${i + 1}: ${text}`,
    })),
]);

function label(field: string): string {
    const text = t(`crm:field.${field === 'country_code' ? 'country' : field}`);

    return contact.includes(field)
        ? `${t('crm:section.contacts')}: ${text}`
        : text;
}

function forget(): void {
    columns.value = null;
    mapping.value = {};
    showColumns.value = false;
    checked.value = null;
    upload.clearErrors();
}

// Another file has not been checked yet, and neither has a file with other columns.
watch(() => upload.file, forget);
watch(open, (shown) => {
    if (shown) {
        // A list given to the assistant (S-1864) is taken once.
        upload.file = handedFile.value;
        handedFile.value = null;
        forget();
    }
});
function choose(field: string, column: string): void {
    mapping.value[field] = column;
    checked.value = null;
}

/** First the check, then the import. The server reads and checks the file both times. */
function send(): void {
    const sent = upload.file;

    if (!sent) {
        return;
    }
    const preview = !ready.value;
    const chosen = columns.value === null ? {} : { mapping: mapping.value };
    upload
        .transform(({ file }) => ({ file, preview, ...chosen }))
        .post(CompanyImportController.store.url(), {
            preserveScroll: true,
            forceFormData: true,
            onError: () => {
                if (upload.file !== sent) {
                    upload.clearErrors();
                }
            },
            onSuccess: async (page) => {
                // Another file was chosen meanwhile: this answer is not about it.
                if (upload.file !== sent) {
                    return;
                }
                if (!preview) {
                    open.value = false;

                    return;
                }
                const answer = (page.flash as { companyImport?: Check })
                    .companyImport;
                if (!answer) {
                    return;
                }
                columns.value = answer.columns;
                mapping.value = Object.fromEntries(
                    fields.value.map((f) => [
                        f,
                        String(answer.mapping[f] ?? ''),
                    ]),
                );
                checked.value = answer;
                showColumns.value = missing.value.length > 0;
                await nextTick();
                results.value?.scrollIntoView?.({ block: 'nearest' });
            },
        });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        wide
        :title="$t('crm:import.title')"
        :description="$t('crm:import.help')"
        :save="
            ready
                ? $t('crm:import.run', { count: checked!.new })
                : $t('crm:import.check')
        "
        :processing="upload.processing"
        @submit="send"
    >
        <FileDrop
            v-model="upload.file"
            class="sm:col-span-2"
            name="file"
            accept=".csv,.xlsx,text/csv"
            :label="$t('crm:import.file')"
            help=".csv, .xlsx"
            :error="errors.file ?? errors.mapping"
        />
        <details
            v-if="columns"
            :open="showColumns"
            class="rounded-lg border px-4 sm:col-span-2"
            data-test="import-columns"
        >
            <summary class="cursor-pointer py-2.5 text-sm font-medium">
                {{ $t('crm:import.mapping') }}
            </summary>
            <p class="pb-3 text-sm text-muted-foreground">
                {{ $t('crm:import.mapping_help') }}
            </p>
            <div class="grid gap-4 pb-4 sm:grid-cols-2">
                <SelectField
                    v-for="field in fields"
                    :key="field"
                    :model-value="mapping[field] ?? ''"
                    :name="`mapping.${field}`"
                    :label="
                        required.includes(field)
                            ? `${label(field)} *`
                            : label(field)
                    "
                    :errors="errors"
                    :options="columnOptions"
                    @update:model-value="choose(field, $event)"
                />
            </div>
        </details>
        <p
            v-if="columns && missing.length > 0"
            role="alert"
            class="text-sm text-destructive sm:col-span-2"
            data-test="import-missing"
        >
            {{
                $t('crm:import.incomplete', {
                    fields: missing.map(label).join(', '),
                })
            }}
        </p>
        <p
            v-else-if="columns && !checked"
            role="status"
            class="text-sm sm:col-span-2"
        >
            {{ $t('crm:import.changed') }}
        </p>
        <section
            v-else-if="checked"
            ref="results"
            class="min-w-0 space-y-2 text-sm sm:col-span-2"
            data-test="import-result"
        >
            <p role="status" class="font-medium">
                {{
                    $t('crm:import.result', {
                        rows: checked.rows,
                        new: checked.new,
                        double: checked.double,
                        failed: checked.failed,
                    })
                }}
            </p>
            <p
                v-if="checked.double + checked.failed > 0"
                class="text-muted-foreground"
            >
                {{ $t('crm:import.skipped') }}
            </p>
            <p v-if="checked.new > 0">
                {{ $t('crm:import.tax_statuses') }}:
                <template
                    v-for="(count, status, i) in checked.tax_statuses"
                    :key="status"
                    >{{ i ? ' · ' : '' }}{{ $t(`crm:tax.${status}`) }}:
                    {{ formatPlain(count) }}</template
                >
            </p>
            <p v-if="checked.tax_assumed > 0">
                {{
                    $t('crm:import.tax_assumed', {
                        count: checked.tax_assumed,
                    })
                }}
            </p>
            <p v-if="cut" class="text-muted-foreground">
                {{ $t('crm:import.shown') }}
            </p>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="heading in [
                                    'import.row',
                                    'import.state',
                                    'field.name',
                                    'import.details',
                                ]"
                                :key="heading"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`crm:${heading}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in checked.items"
                            :key="item.row"
                            class="border-t align-top"
                        >
                            <td class="px-3 py-2 tabular-nums">
                                {{ item.row }}
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap"
                                :class="
                                    item.status === 'error' &&
                                    'text-destructive'
                                "
                            >
                                {{ $t(`crm:import.status.${item.status}`) }}
                            </td>
                            <td class="px-3 py-2 break-words" dir="auto">
                                {{ item.name }}
                            </td>
                            <td class="px-3 py-2">
                                <template v-if="item.status === 'new'">
                                    <bdi
                                        >{{ item.city }},
                                        {{
                                            countryName(
                                                item.country_code,
                                                locale,
                                            )
                                        }}</bdi
                                    >
                                    · {{ $t(`crm:tax.${item.tax_status}`) }}
                                </template>
                                <p v-for="m in item.messages" :key="m">
                                    {{ m }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </FormDialog>
</template>

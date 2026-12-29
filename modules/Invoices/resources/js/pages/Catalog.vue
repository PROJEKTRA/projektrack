<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Package } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import CatalogController from '@/actions/Modules/Invoices/Http/CatalogController';
import EmptyState from '@/components/EmptyState.vue';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatDecimal } from '@/lib/decimal';
import { rateClasses as classLabels } from '@/lib/rateClasses';

interface Item {
    id: string;
    name: string;
    description: string;
    unit: string;
    unit_price: string;
    currency: string;
    locale: string;
    rate_class: string;
    stock_kept: boolean;
    stock_negative: boolean;
    stock: string;
}

interface Movement {
    id: string;
    kind: string;
    quantity: string;
    reason: string | null;
    note: string | null;
    at: string;
}

const props = defineProps<{
    items: Item[];
    country: string | null;
    rateClasses: string[];
    currency: string;
    locale: string;
    history?: { item_id: string; movements: Movement[] } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('invoices:catalog.title'),
                href: CatalogController.index(),
            },
        ],
    }),
});

/** What the server says about a file before anything of it is saved. */
interface Check {
    rows: number;
    added: number;
    failed: number;
    errors: { row: number; field: string; message: string }[];
}

const columns =
    'name, description, unit, unit_price, currency, locale, rate_class';
const units = ['piece', 'hour', 'day', 'flat'];
const labels = classLabels();
const open = ref(false);
const editing = ref<Item | null>(null);
const removing = ref<Item | null>(null);
const form = useForm({
    name: '',
    description: '',
    unit: 'piece',
    unit_price: '',
    currency: props.currency,
    locale: props.locale,
    rate_class: props.rateClasses[0] ?? 'standard',
    stock_kept: false,
    stock_negative: false,
});
const removal = useForm({});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function start(item: Item | null): void {
    editing.value = item;
    form.clearErrors();
    form.defaults({
        name: item?.name ?? '',
        description: item?.description ?? '',
        unit: item?.unit ?? 'piece',
        unit_price: item?.unit_price ?? '',
        currency: item?.currency ?? props.currency,
        locale: item?.locale ?? props.locale,
        rate_class: item?.rate_class ?? props.rateClasses[0] ?? 'standard',
        stock_kept: item?.stock_kept ?? false,
        stock_negative: item?.stock_negative ?? false,
    });
    form.reset();
    open.value = true;
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    if (editing.value) {
        form.put(CatalogController.update.url(editing.value.id), options);
    } else {
        form.post(CatalogController.store.url(), options);
    }
}

const importing = ref(false);
const upload = useForm<{ file: File | null; preview: boolean }>({
    file: null,
    preview: true,
});
const uploadErrors = computed(
    () => upload.errors as Record<string, string | undefined>,
);
const checked = ref<Check | null>(null);
const ready = computed(() => checked.value?.failed === 0);
// Another file has not been checked yet.
watch(
    () => upload.file,
    () => {
        checked.value = null;
        upload.clearErrors();
    },
);

function startImport(): void {
    upload.reset();
    upload.clearErrors();
    checked.value = null;
    importing.value = true;
}

/** First the check, then, for a file without errors, the import. */
function sendImport(): void {
    const sent = upload.file;

    if (!sent) {
        return;
    }

    upload.preview = !ready.value;
    upload.post(CatalogController.importMethod.url(), {
        preserveScroll: true,
        onError: () => {
            if (upload.file !== sent) {
                upload.clearErrors();
            }
        },
        onSuccess: (page) => {
            // Another file was chosen meanwhile: this answer is not about it.
            if (upload.file !== sent) {
                return;
            }
            if (upload.preview) {
                checked.value =
                    (page.flash as { catalogImport?: Check }).catalogImport ??
                    null;
            } else {
                importing.value = false;
            }
        },
    });
}

function askRemove(item: Item): void {
    removal.clearErrors();
    removing.value = item;
}

const removalErrors = computed(
    () => removal.errors as Record<string, string | undefined>,
);

// Stock of one item (S-1741): its movements are asked for when it is opened.
const anyStock = computed(() => props.items.some((i) => i.stock_kept));
const stockId = ref<string | null>(null);
const stocked = computed(
    () => props.items.find((i) => i.id === stockId.value) ?? null,
);
const movements = computed(() =>
    props.history && props.history.item_id === stockId.value
        ? props.history.movements
        : null,
);
const movement = useForm({ kind: 'receipt', quantity: '', reason: '' });
const movementErrors = computed(
    () => movement.errors as Record<string, string | undefined>,
);

function openStock(item: Item): void {
    movement.clearErrors();
    movement.kind = 'receipt';
    movement.quantity = '';
    movement.reason = '';
    stockId.value = item.id;
    router.get(
        CatalogController.index.url(),
        { stock: item.id },
        {
            only: ['history'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
}

function record(): void {
    if (stockId.value) {
        movement.post(CatalogController.storeMovement.url(stockId.value), {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                movement.quantity = '';
                movement.reason = '';
            },
        });
    }
}

function remove(): void {
    if (removing.value) {
        removal.delete(CatalogController.destroy.url(removing.value.id), {
            preserveScroll: true,
            onSuccess: () => (removing.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('invoices:catalog.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('invoices:catalog.title')"
                :description="$t('invoices:catalog.description')"
            />
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="secondary" class="min-h-10">
                    <a
                        :href="CatalogController.exportMethod.url()"
                        download
                        data-test="export-catalog"
                        >{{ $t('invoices:catalog.export') }}</a
                    >
                </Button>
                <Button
                    variant="secondary"
                    class="min-h-10"
                    data-test="import-catalog"
                    @click="startImport"
                    >{{ $t('invoices:catalog.import') }}</Button
                >
                <Button
                    class="min-h-10"
                    data-test="new-item"
                    @click="start(null)"
                    >{{ $t('invoices:catalog.new') }}</Button
                >
            </div>
        </div>
        <EmptyState
            v-if="items.length === 0"
            :icon="Package"
            :title="$t('invoices:catalog.empty')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm" data-test="catalog">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'name',
                                'unit',
                                'price',
                                'currency',
                                'locale',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`invoices:catalog.${c}`) }}
                        </th>
                        <th
                            v-if="anyStock"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('invoices:stock.title') }}
                        </th>
                        <th scope="col" class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="i in items" :key="i.id" class="border-t">
                        <td class="px-3 py-2">{{ i.name }}</td>
                        <td class="px-3 py-2">
                            {{ $t(`invoices:catalog.unit.${i.unit}`) }}
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            <bdi>{{ formatDecimal(i.unit_price, 2) }}</bdi>
                        </td>
                        <td class="px-3 py-2">{{ i.currency }}</td>
                        <td class="px-3 py-2">{{ i.locale }}</td>
                        <td v-if="anyStock" class="px-3 py-2">
                            <Button
                                v-if="i.stock_kept"
                                variant="secondary"
                                size="sm"
                                class="min-h-10 min-w-10 tabular-nums"
                                :data-test="`stock-${i.id}`"
                                :aria-label="`${$t('invoices:stock.of', { name: i.name })}: ${formatDecimal(i.stock)}`"
                                @click="openStock(i)"
                                ><bdi>{{ formatDecimal(i.stock) }}</bdi></Button
                            >
                        </td>
                        <td class="px-3 py-2 text-end">
                            <Button
                                variant="ghost"
                                size="sm"
                                :data-test="`edit-${i.id}`"
                                @click="start(i)"
                                >{{ $t('invoices:catalog.edit') }}</Button
                            >
                            <Button
                                variant="ghost"
                                size="sm"
                                :data-test="`remove-${i.id}`"
                                @click="askRemove(i)"
                                >{{ $t('invoices:catalog.remove') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="open"
        :title="
            editing ? $t('invoices:catalog.edit') : $t('invoices:catalog.new')
        "
        :save="$t('invoices:blocks.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :maxlength="120"
            :label="$t('invoices:catalog.name')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.description"
            name="description"
            :maxlength="500"
            :label="$t('invoices:catalog.text')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.unit"
            name="unit"
            :label="$t('invoices:catalog.unit')"
            :errors="errors"
            :options="
                units.map((value) => ({
                    value,
                    text: $t(`invoices:catalog.unit.${value}`),
                }))
            "
        />
        <TextField
            v-model="form.unit_price"
            name="unit_price"
            decimal
            :label="$t('invoices:catalog.price')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.currency"
            name="currency"
            :maxlength="3"
            :label="$t('invoices:catalog.currency')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.locale"
            name="locale"
            :maxlength="12"
            :label="$t('invoices:catalog.locale')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.rate_class"
            name="rate_class"
            :label="$t('invoices:catalog.rate_class')"
            :errors="errors"
            :options="labels"
        />
        <label class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2">
            <input
                v-model="form.stock_kept"
                type="checkbox"
                name="stock_kept"
                class="size-4"
            />
            {{ $t('invoices:stock.kept') }}
        </label>
        <label
            v-if="form.stock_kept"
            class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2"
        >
            <input
                v-model="form.stock_negative"
                type="checkbox"
                name="stock_negative"
                class="size-4"
            />
            {{ $t('invoices:stock.negative') }}
        </label>
    </FormDialog>

    <FormDialog
        :open="stocked !== null"
        :title="$t('invoices:stock.of', { name: stocked?.name ?? '' })"
        :description="
            stocked
                ? $t('invoices:stock.now', {
                      quantity: formatDecimal(stocked.stock),
                      unit: $t(`invoices:catalog.unit.${stocked.unit}`),
                  })
                : ''
        "
        :save="$t('invoices:stock.record')"
        :processing="movement.processing"
        @update:open="stockId = null"
        @submit="record"
    >
        <SelectField
            v-model="movement.kind"
            name="kind"
            :label="$t('invoices:stock.kind')"
            :errors="movementErrors"
            :options="
                ['receipt', 'correction'].map((value) => ({
                    value,
                    text: $t(`invoices:stock.kind.${value}`),
                }))
            "
        />
        <!-- A decimal keyboard may have no minus sign, which a correction needs. -->
        <TextField
            v-model="movement.quantity"
            name="quantity"
            decimal
            :inputmode="movement.kind === 'receipt' ? 'decimal' : undefined"
            :label="$t('invoices:stock.quantity')"
            :errors="movementErrors"
            required
        />
        <template v-if="movement.kind === 'correction'">
            <TextField
                v-model="movement.reason"
                class="sm:col-span-2"
                name="reason"
                :maxlength="200"
                :label="$t('invoices:stock.reason')"
                :errors="movementErrors"
                required
            />
            <p class="text-sm text-muted-foreground sm:col-span-2">
                {{ $t('invoices:stock.correction_help') }}
            </p>
        </template>
        <div v-if="movements" class="min-w-0 overflow-x-auto sm:col-span-2">
            <p v-if="movements.length === 0" class="text-sm">
                {{ $t('invoices:stock.none') }}
            </p>
            <table v-else class="w-full text-sm" data-test="movements">
                <caption class="pb-2 text-start font-medium">
                    {{
                        $t('invoices:stock.movements')
                    }}
                </caption>
                <thead class="text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in ['date', 'kind', 'quantity', 'reason']"
                            :key="c"
                            scope="col"
                            class="py-1 pe-3 text-start font-medium"
                        >
                            {{ $t(`invoices:stock.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="m in movements" :key="m.id" class="border-t">
                        <td class="py-1 pe-3">
                            <bdi>{{ formatDateTime(m.at) }}</bdi>
                        </td>
                        <td class="py-1 pe-3">
                            {{ $t(`invoices:stock.kind.${m.kind}`) }}
                        </td>
                        <td class="py-1 pe-3 tabular-nums">
                            <bdi>{{ formatDecimal(m.quantity) }}</bdi>
                        </td>
                        <td class="py-1">
                            <bdi>{{ m.note ?? m.reason }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </FormDialog>

    <FormDialog
        v-model:open="importing"
        :title="$t('invoices:catalog.import.title')"
        :description="$t('invoices:catalog.import.help', { columns })"
        :save="
            ready
                ? $t('invoices:catalog.import.run')
                : $t('invoices:catalog.import.check')
        "
        :processing="upload.processing"
        @submit="sendImport"
    >
        <FileDrop
            v-model="upload.file"
            class="sm:col-span-2"
            name="file"
            accept=".csv,text/csv"
            :label="$t('invoices:catalog.import.file')"
            help=".csv"
            :error="uploadErrors.file"
        />
        <p
            v-if="ready"
            role="status"
            class="text-sm sm:col-span-2"
            data-test="import-ready"
        >
            {{ $t('invoices:catalog.import.ready', { count: checked!.rows }) }}
        </p>
        <div
            v-else-if="checked"
            role="alert"
            class="space-y-2 text-sm sm:col-span-2"
            data-test="import-errors"
        >
            <p class="font-medium text-destructive">
                {{
                    $t('invoices:catalog.import.failed', {
                        count: checked.failed,
                    })
                }}
            </p>
            <ul class="max-h-60 space-y-1 overflow-y-auto">
                <li v-for="(e, i) in checked.errors" :key="i">
                    <span class="font-medium">{{
                        $t('invoices:catalog.import.row', { row: e.row })
                    }}</span>
                    <bdi v-if="e.field" class="ms-2 text-muted-foreground">{{
                        e.field
                    }}</bdi>
                    <span class="ms-2">{{ e.message }}</span>
                </li>
            </ul>
        </div>
    </FormDialog>

    <FormDialog
        :open="removing !== null"
        :title="$t('invoices:catalog.remove')"
        :description="removing?.name ?? ''"
        :save="$t('invoices:catalog.remove')"
        :processing="removal.processing"
        @update:open="removing = null"
        @submit="remove"
    >
        <InputError class="sm:col-span-2" :message="removalErrors.item" />
    </FormDialog>
</template>

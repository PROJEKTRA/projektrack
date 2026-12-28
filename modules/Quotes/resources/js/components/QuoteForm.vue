<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2, Undo2 } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import EditorLayout from '@/components/EditorLayout.vue';
import InputError from '@/components/InputError.vue';
import PdfPreview from '@/components/PdfPreview.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { rateClasses } from '@/lib/rateClasses';
import { decideAi } from '@/lib/ai';
import TextBlocks, {
    type Block,
} from '../../../../Invoices/resources/js/components/TextBlocks.vue';
import { plain } from '../figures';
import type { CatalogChoice, Line, Proposal, Role, Version } from '../types';
import DraftHelp from './DraftHelp.vue';

/**
 * Writes the draft; from a sent version the server makes the next one. A draft
 * shows as it would print, from what is typed here, in the shared editor of
 * documents (S-1703).
 */
const props = defineProps<{
    quoteId: string;
    title: string;
    version: Version;
    roles: Role[];
    costs: boolean;
    past: { value: string; text: string }[] | null;
    /** Saved texts of the invoice module, for who may keep them; empty otherwise. */
    textBlocks?: Block[];
    textLocale?: string;
    /** Items of the catalogue of the invoice module in the currency of the quote: copied into a line. */
    catalog?: CatalogChoice[];
}>();
const emit = defineEmits<{ close: [] }>();
const textId = useId();

const form = useForm({
    seen: props.version.seen,
    title: props.title,
    valid_until: props.version.valid_until,
    discount: props.version.discount,
    intro: props.version.intro ?? '',
    closing: props.version.closing ?? '',
    lines: props.version.lines.map((l): Line => ({
        id: l.id,
        kind: l.kind,
        job_role_id: l.job_role_id ?? '',
        catalog_item_id: l.catalog_item_id ?? null,
        description: l.description,
        quantity: plain(l.quantity),
        unit: l.unit,
        unit_price: plain(l.unit_price, 2),
        unit_cost: plain(l.unit_cost ?? null, l.unit_cost ? 2 : 0),
        discount: l.discount,
        rate_class: l.rate_class,
        choice: l.choice,
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const options = (prefix: string, values: string[]) =>
    values.map((value) => ({ value, text: t(`${prefix}.${value}`) }));

const live = computed(() => props.version.status === 'draft');
/** All that the form holds, as "Save" would send it. */
const previewInput = computed(() => form.data());

function blank(): Line {
    return {
        id: null,
        kind: 'hours',
        job_role_id: '',
        catalog_item_id: null,
        description: '',
        quantity: '1',
        unit: 'hour',
        unit_price: '',
        unit_cost: '',
        discount: '0',
        rate_class: 'standard',
        choice: 'included',
    };
}

function add(): void {
    form.lines.push(blank());
}

const picked = ref('');
// A quote takes no negative price.
const items = computed(() =>
    (props.catalog ?? []).filter((c) => !c.unit_price.startsWith('-')),
);

/** A line with the values of the item, as on an invoice draft. */
function fromCatalog(): void {
    const item = items.value.find((c) => c.id === picked.value);

    if (item) {
        // Hours at another tax class than standard are no time to be booked.
        const kind =
            item.unit === 'hour' && item.rate_class === 'standard'
                ? 'hours'
                : item.unit === 'piece'
                  ? 'material'
                  : 'fixed';
        form.lines.push({
            ...blank(),
            kind,
            catalog_item_id: item.id,
            description: item.description,
            unit: item.unit,
            unit_price: item.unit_price,
            rate_class: item.rate_class,
        });
    }

    picked.value = '';
}

/** Drafts of AI in this form, until they are saved or left. */
const proposed = ref<string[]>([]);

function fill(proposal: Proposal): void {
    proposed.value.push(proposal.request);
    form.intro ||= proposal.intro;
    form.closing ||= proposal.closing;

    for (const p of proposal.lines) {
        const added = { ...blank(), description: p.description };
        useKind(added, p.kind);

        if (p.job_role_id) {
            useRole(added, p.job_role_id);
        }

        form.lines.push({
            ...added,
            quantity: plain(p.quantity),
            unit: p.unit,
            choice: p.choice,
        });
    }
}

function leave(saved: boolean): void {
    proposed.value.forEach((id) => decideAi(id, saved));
    emit('close');
}

/** The role brings its rates of today and, when empty, its name. */
function useRole(line: Line, id: string): void {
    const role = props.roles.find((r) => r.id === id);
    line.job_role_id = id;

    if (role) {
        line.unit_price = plain(role.sales, 2);
        line.unit_cost = plain(role.cost, role.cost ? 2 : 0);
        line.description ||= role.name;
    }
}

function useKind(line: Line, kind: string): void {
    line.kind = kind;
    line.unit = kind === 'hours' ? 'hour' : kind === 'fixed' ? 'flat' : 'piece';

    if (kind === 'hours') {
        line.rate_class = 'standard';
    }
}

function move(i: number, by: number): void {
    const [line] = form.lines.splice(i, 1);
    form.lines.splice(i + by, 0, line);
}

// The last removed position, kept until it is put back or another is removed.
const removed = ref<{ line: Line; index: number } | null>(null);

function remove(index: number): void {
    const [line] = form.lines.splice(index, 1);
    removed.value = line ? { line, index } : null;
}

function undo(): void {
    if (removed.value) {
        form.lines.splice(removed.value.index, 0, removed.value.line);
        removed.value = null;
    }
}

function save(): void {
    form.put(QuoteController.update.url(props.quoteId), {
        preserveScroll: 'errors',
        onSuccess: () => leave(true),
    });
}
</script>

<template>
    <EditorLayout
        :title="live ? $t('quotes:editor.title') : $t('quotes:edit_sent')"
        :back="live ? undefined : $t('core:common.back')"
        :steps="[$t('quotes:live.edit'), $t('core:preview.open')]"
        :processing="form.processing"
        :unsaved="() => form.isDirty"
        data-test="quote-editor"
        @save="save"
        @close="leave(false)"
    >
        <template #actions>
            <Button
                type="submit"
                class="min-h-10"
                :disabled="form.processing"
                data-test="save-quote"
                >{{ $t('quotes:save') }}</Button
            >
        </template>
        <!-- The fields follow the width of their column, not of the screen. -->
        <div class="@container space-y-6" data-test="quote-fields">
            <p v-if="!live" class="text-sm text-muted-foreground">
                {{ $t('quotes:edit_sent_description') }}
            </p>
            <DraftHelp
                v-if="past"
                :quote-id="quoteId"
                :past="past"
                @proposal="fill"
            />
            <div class="grid gap-4 @xs:grid-cols-2 @xl:grid-cols-4">
                <TextField
                    v-model="form.title"
                    class="@xs:col-span-2"
                    name="title"
                    :maxlength="191"
                    :label="$t('quotes:field.title')"
                    :errors="errors"
                    required
                />
                <TextField
                    v-model="form.valid_until"
                    name="valid_until"
                    type="date"
                    :label="$t('quotes:field.valid_until')"
                    :errors="errors"
                    required
                />
                <TextField
                    v-model="form.discount"
                    name="discount"
                    inputmode="decimal"
                    :label="$t('quotes:field.discount')"
                    :errors="errors"
                />
            </div>
            <div
                v-for="key in ['intro', 'closing'] as const"
                :key="key"
                class="flex flex-col gap-1.5"
            >
                <Label :for="`${textId}-${key}`">{{
                    $t(`quotes:field.${key}`)
                }}</Label>
                <textarea
                    :id="`${textId}-${key}`"
                    v-model="form[key]"
                    :name="key"
                    rows="3"
                    maxlength="5000"
                    dir="auto"
                    class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                />
                <InputError :message="errors[key]" />
                <TextBlocks
                    v-if="textLocale"
                    v-model="form[key]"
                    :blocks="textBlocks ?? []"
                    :kind="key"
                    :locale="textLocale ?? ''"
                />
            </div>

            <fieldset
                v-for="(line, i) in form.lines"
                :key="i"
                class="grid gap-3 rounded-lg border p-3 @xs:grid-cols-2 @xl:grid-cols-4"
                :data-test="`line-${i}`"
            >
                <legend class="px-1 text-sm text-muted-foreground">
                    {{ $t('quotes:costing.position') }} {{ i + 1 }}
                </legend>
                <SelectField
                    :model-value="line.kind"
                    :name="`lines.${i}.kind`"
                    :label="$t('quotes:field.kind')"
                    :errors="errors"
                    :options="
                        options('quotes:kind', [
                            'hours',
                            'fixed',
                            'material',
                            'license',
                        ])
                    "
                    @update:model-value="useKind(line, $event)"
                />
                <SelectField
                    v-if="line.kind === 'hours'"
                    :model-value="line.job_role_id"
                    :name="`lines.${i}.job_role_id`"
                    :label="$t('quotes:field.job_role')"
                    :errors="errors"
                    :options="[
                        { value: '', text: $t('quotes:no_job_role') },
                        ...roles
                            .filter(
                                (r) => !r.retired || r.id === line.job_role_id,
                            )
                            .map((r) => ({
                                value: r.id,
                                text: r.name,
                            })),
                    ]"
                    @update:model-value="useRole(line, $event)"
                />
                <SelectField
                    v-else
                    v-model="line.unit"
                    :name="`lines.${i}.unit`"
                    :label="$t('quotes:field.unit')"
                    :errors="errors"
                    :options="
                        options('invoices:unit', [
                            'flat',
                            'piece',
                            'day',
                            'hour',
                        ])
                    "
                />
                <SelectField
                    v-model="line.choice"
                    :name="`lines.${i}.choice`"
                    :label="$t('quotes:field.choice')"
                    :errors="errors"
                    :options="
                        options('quotes:choice', [
                            'included',
                            'optional',
                            'alternative',
                        ])
                    "
                />
                <SelectField
                    v-if="line.kind !== 'hours'"
                    v-model="line.rate_class"
                    :name="`lines.${i}.rate_class`"
                    :label="$t('quotes:field.rate_class')"
                    :errors="errors"
                    :options="rateClasses()"
                />
                <p
                    v-if="line.choice === 'alternative'"
                    class="col-span-full text-sm text-muted-foreground"
                >
                    {{ $t('quotes:alternative_help') }}
                </p>
                <TextField
                    v-model="line.description"
                    class="col-span-full"
                    :name="`lines.${i}.description`"
                    :maxlength="500"
                    :label="$t('quotes:field.description')"
                    :errors="errors"
                    required
                />
                <TextField
                    v-model="line.quantity"
                    :name="`lines.${i}.quantity`"
                    inputmode="decimal"
                    :label="$t('quotes:field.quantity')"
                    :errors="errors"
                    required
                />
                <TextField
                    v-model="line.unit_price"
                    :name="`lines.${i}.unit_price`"
                    inputmode="decimal"
                    :label="$t('quotes:field.unit_price')"
                    :errors="errors"
                    required
                />
                <TextField
                    v-if="costs"
                    v-model="line.unit_cost"
                    :name="`lines.${i}.unit_cost`"
                    inputmode="decimal"
                    :label="$t('quotes:field.unit_cost')"
                    :errors="errors"
                />
                <TextField
                    v-model="line.discount"
                    :name="`lines.${i}.discount`"
                    inputmode="decimal"
                    :label="$t('quotes:field.discount')"
                    :errors="errors"
                />
                <InputError
                    class="col-span-full"
                    :message="errors[`lines.${i}.catalog_item_id`]"
                />
                <div class="col-span-full flex gap-1">
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :disabled="i === 0"
                        :aria-label="$t('projects:move_up')"
                        @click="move(i, -1)"
                        ><ArrowUp class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        :disabled="i === form.lines.length - 1"
                        :aria-label="$t('projects:move_down')"
                        @click="move(i, 1)"
                        ><ArrowDown class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        data-test="remove-line"
                        @click="remove(i)"
                        ><Trash2 class="size-4" />{{
                            $t('quotes:remove')
                        }}</Button
                    >
                </div>
            </fieldset>
            <div
                v-if="removed"
                role="status"
                class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted/50 px-3 py-2 text-sm"
            >
                <span>{{ $t('quotes:line_removed') }}</span>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    class="min-h-10"
                    data-test="undo-line"
                    @click="undo"
                    ><Undo2 class="size-4" />{{ $t('quotes:undo') }}</Button
                >
            </div>
            <Button
                type="button"
                variant="secondary"
                class="min-h-10"
                data-test="add-line"
                @click="add"
                ><Plus class="size-4" />{{ $t('quotes:add_line') }}</Button
            >
            <SelectField
                v-if="items.length"
                v-model="picked"
                name="catalog_item"
                :label="$t('invoices:catalog.add')"
                :errors="{}"
                :options="[
                    { value: '', text: '' },
                    ...items.map((c) => ({
                        value: c.id,
                        text: c.name,
                    })),
                ]"
                @update:model-value="fromCatalog"
            />
            <!-- Marked as invalid: the editor scrolls to it after a refused save. -->
            <div
                v-if="errors.lines || errors.quote"
                data-test="quote-refused"
                role="alert"
                aria-invalid="true"
                tabindex="-1"
            >
                <InputError :message="errors.lines" />
                <InputError :message="errors.quote" />
            </div>
        </div>
        <template v-if="live" #preview>
            <PdfPreview
                :url="QuoteController.livePreview.url(quoteId)"
                :body="previewInput"
                :name="$t('core:preview.open')"
            />
        </template>
    </EditorLayout>
</template>

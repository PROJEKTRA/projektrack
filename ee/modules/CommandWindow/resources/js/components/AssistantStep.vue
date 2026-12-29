<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
// One proposed step as a filled form; the person changes, leaves out or confirms it (S-1862, S-1863).
import { Link } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { useId, watch } from 'vue';
import CountryField from '@/components/CountryField.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { readDecimal } from '@/lib/decimal';
import { formatHours, parseHours } from '@/lib/hours';
import AssistantLines from './AssistantLines.vue';
import { canTakeAll, chosenOf, optionsOf, takeAll } from '../talk';
import type { Field, Line, Option, Step } from '../talk';

const props = defineProps<{
    steps: Step[];
    /** Confirmed or discarded: only what became of it is shown. */
    closed: boolean;
    /** More than one: each can be left out. */
    several: boolean;
}>();
const emit = defineEmits<{ open: [] }>();
const step = defineModel<Step>({ required: true });
const id = useId();

const options = (field: Field): Option[] =>
    optionsOf(field, step.value, props.steps);

/** Several matches are not decided for the person. */
const asked = (field: Field): Option[] => {
    const all = options(field);

    return field.required && step.value.values[field.name] !== ''
        ? all
        : [{ value: '', text: '' }, ...all];
};

const hangs = (field: Field): string =>
    field.by === null ? '' : String(step.value.values[field.by] ?? '');
/** What was meant can be chosen: not while the step that makes it is left out. */
const meant = (field: Field): boolean =>
    options(field).some((o) => o.value === field.value);
const state = (field: Field): string => `${hangs(field)} ${meant(field)}`;
const before = Object.fromEntries(
    step.value.fields.map((field) => [field.name, state(field)]),
);

// What a choice hangs on changed: what no longer fits is chosen anew, but only what is certain.
watch(
    () =>
        step.value.fields
            .filter((field) => field.kind === 'choice')
            .map((field) => ({ field, all: options(field) })),
    (choices) => {
        for (const { field, all } of choices) {
            const now = step.value.values[field.name];
            const changed = before[field.name] !== state(field);
            before[field.name] = state(field);

            if (now === '' ? changed : !all.some((o) => o.value === now)) {
                step.value.values[field.name] = meant(field)
                    ? String(field.value)
                    : chosenOf(field, step.value.values);
            }
        }
    },
    { immediate: true, deep: true },
);

const text = (field: Field): string => String(step.value.values[field.name]);
const hours = (field: Field): string => {
    const minutes = text(field);

    return /^\d+$/.test(minutes) ? formatHours(Number(minutes)) : minutes;
};

function set(field: Field, value: string | boolean | Line[]): void {
    step.value.values[field.name] = value;
    delete step.value.errors[field.name];
}

/** Typed as "1:30" or "1,5"; what is neither is refused by the program, which would take bare digits as minutes. */
const setHours = (field: Field, value: string): void =>
    set(
        field,
        String(
            parseHours(readDecimal(value)) ??
                value.replace(/^\s*\d+\s*$/, '$& h'),
        ),
    );
</script>

<template>
    <section
        :aria-labelledby="`${id}-title`"
        class="space-y-3 rounded-lg border p-4"
        data-test="assistant-step"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h3
                :id="`${id}-title`"
                class="min-w-0 flex-1 text-sm font-medium"
                :class="step.skipped && 'text-muted-foreground'"
            >
                {{ step.title ?? $t('command_window:not_done') }}
                <bdi v-if="step.skipped && step.name">: {{ step.name }}</bdi>
            </h3>
            <span
                v-if="step.skipped && !step.done"
                class="text-sm text-muted-foreground"
                >{{ $t('command_window:skipped') }}</span
            >
            <Button
                v-if="several && step.action && !step.done && !closed"
                type="button"
                variant="ghost"
                class="h-10"
                data-test="assistant-skip"
                :aria-label="`${step.skipped ? $t('command_window:take') : $t('command_window:skip')}: ${step.name ?? step.title}`"
                @click="step.skipped = !step.skipped"
                >{{
                    step.skipped
                        ? $t('command_window:take')
                        : $t('command_window:skip')
                }}</Button
            >
        </div>

        <p v-if="step.action === null" class="text-sm">{{ step.message }}</p>
        <p
            v-else-if="step.done"
            class="flex items-start gap-2 text-sm"
            data-test="assistant-done"
        >
            <Check class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <Link
                v-if="step.done.url"
                :href="step.done.url"
                class="font-medium underline"
                @click="emit('open')"
                ><bdi>{{ step.done.text }}</bdi></Link
            >
            <bdi v-else>{{ step.done.text }}</bdi>
        </p>
        <template v-else-if="!step.skipped && !closed">
            <Button
                v-if="canTakeAll(step)"
                type="button"
                variant="outline"
                class="h-10"
                data-test="assistant-take-all"
                @click="takeAll(step)"
                >{{ $t('command_window:document.take_all') }}</Button
            >
            <div class="grid items-start gap-4 sm:grid-cols-2">
                <!-- The value and below it the line of the document it is from (S-1864). -->
                <div
                    v-for="field in step.fields"
                    :key="field.name"
                    class="min-w-0"
                    :class="
                        ['long', 'yes', 'lines'].includes(field.kind) &&
                        'sm:col-span-2'
                    "
                >
                    <SelectField
                        v-if="field.kind === 'choice'"
                        :name="field.name"
                        :label="field.label"
                        :errors="step.errors"
                        :options="
                            asked(field).map((o) =>
                                o.value === ''
                                    ? {
                                          value: '',
                                          text: $t('command_window:choose'),
                                      }
                                    : o,
                            )
                        "
                        :model-value="text(field)"
                        :required="field.required"
                        @update:model-value="set(field, $event)"
                    />
                    <CountryField
                        v-else-if="field.kind === 'country'"
                        :name="field.name"
                        :label="field.label"
                        :errors="step.errors"
                        :model-value="text(field)"
                        @update:model-value="set(field, $event)"
                    />
                    <div v-else-if="field.kind === 'long'">
                        <!-- Two steps can have a field of one name: the id is of this step. -->
                        <Label :for="`${id}-${field.name}`">{{
                            field.label
                        }}</Label>
                        <textarea
                            :id="`${id}-${field.name}`"
                            :name="field.name"
                            rows="2"
                            dir="auto"
                            class="mt-1.5 w-full rounded-input border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden md:text-sm"
                            :value="text(field)"
                            :aria-invalid="
                                step.errors[field.name] ? true : undefined
                            "
                            @input="
                                set(
                                    field,
                                    ($event.target as HTMLTextAreaElement)
                                        .value,
                                )
                            "
                        ></textarea>
                        <InputError :message="step.errors[field.name]" />
                    </div>
                    <label
                        v-else-if="field.kind === 'yes'"
                        class="flex min-h-10 items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            class="size-4"
                            :name="field.name"
                            :checked="step.values[field.name] === true"
                            @change="
                                set(
                                    field,
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />
                        {{ field.label }}
                    </label>
                    <AssistantLines
                        v-else-if="field.kind === 'lines'"
                        :name="field.name"
                        :label="field.label"
                        :units="field.options"
                        :errors="step.errors"
                        :model-value="step.values[field.name] as Line[]"
                        @update:model-value="set(field, $event)"
                    />
                    <TextField
                        v-else-if="field.kind === 'duration'"
                        :name="field.name"
                        :label="field.label"
                        :errors="step.errors"
                        :model-value="hours(field)"
                        :required="field.required"
                        :placeholder="formatHours(90)"
                        @change="
                            setHours(
                                field,
                                ($event.target as HTMLInputElement).value,
                            )
                        "
                    />
                    <TextField
                        v-else
                        :name="field.name"
                        :label="field.label"
                        :errors="step.errors"
                        :type="
                            field.kind === 'day'
                                ? 'date'
                                : field.kind === 'time'
                                  ? 'time'
                                  : 'text'
                        "
                        :inputmode="
                            field.kind === 'amount' ? 'decimal' : undefined
                        "
                        :model-value="text(field)"
                        :required="field.required"
                        @update:model-value="set(field, String($event ?? ''))"
                    />
                    <p
                        v-if="field.source"
                        class="mt-1.5 text-xs break-words text-muted-foreground"
                        data-test="assistant-source"
                    >
                        {{
                            $t('command_window:document.source', {
                                text: field.source,
                            })
                        }}
                    </p>
                    <p
                        v-if="field.note"
                        class="mt-1.5 text-xs break-words text-muted-foreground"
                        data-test="assistant-field-note"
                    >
                        {{ field.note }}
                    </p>
                    <p
                        v-if="field.note_by?.[hangs(field)]"
                        class="mt-1.5 text-xs break-words text-muted-foreground"
                        data-test="assistant-field-note"
                    >
                        {{ field.note_by[hangs(field)] }}
                    </p>
                </div>
            </div>
            <p v-if="step.note" class="text-sm text-muted-foreground">
                {{ step.note }}
            </p>
        </template>
        <p
            v-if="step.failed"
            role="alert"
            class="text-sm text-destructive"
            data-test="assistant-failed"
        >
            {{ step.failed }}
        </p>
    </section>
</template>

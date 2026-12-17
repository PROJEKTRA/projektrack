<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { SlidersHorizontal } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { COLOURS, FIELDS, LANES, NO_QUICK } from '../board';
import type { Field, Quick, View } from '../board';
import type { Row } from '../types';

/*
 * Above the board (BL-097): a quick filter, the rows and how the cards look.
 * What a person chooses here stays for that person on this device.
 */
const props = defineProps<{
    cards: Row[];
    priorities: string[];
    /** The project shares a display, and whether this person may set it. */
    shared: boolean;
    manage: boolean;
}>();
const emit = defineEmits<{ share: []; unshare: []; team: [] }>();
const view = defineModel<View>('view', { required: true });
const quick = defineModel<Quick>('quick', { required: true });

const id = useId();
const open = ref(false);
const people = computed(() =>
    [
        ...new Map(
            props.cards.flatMap((c) =>
                c.assignee ? [[c.assignee.id, c.assignee.name] as const] : [],
            ),
        ),
    ].sort((a, b) => a[1].localeCompare(b[1])),
);
const filtered = computed(() => Object.values(quick.value).some(Boolean));

function show(field: Field, event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    view.value = {
        ...view.value,
        fields: FIELDS.filter((f) =>
            f === field ? checked : view.value.fields.includes(f),
        ),
    };
}
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-end gap-3">
            <TextField
                v-model="quick.text"
                class="w-full sm:w-56 lg:max-xl:w-36"
                name="board-search"
                type="search"
                :label="$t('work:board.search')"
                :errors="{}"
                autocomplete="off"
            />
            <SelectField
                v-model="quick.assignee"
                class="w-full sm:w-44 lg:max-xl:w-36"
                name="board-assignee"
                :label="$t('work:field.assignee')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('work:board.anyone') },
                    { value: 'none', text: $t('work:none') },
                    ...people.map(([value, text]) => ({ value, text })),
                ]"
            />
            <SelectField
                v-model="quick.priority"
                class="w-full sm:w-40 lg:max-xl:w-36"
                name="board-priority"
                :label="$t('work:field.priority')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('work:board.any_priority') },
                    ...priorities.map((p) => ({
                        value: p,
                        text: $t(`work:priority.${p}`),
                    })),
                ]"
            />
            <SelectField
                :model-value="view.lanes"
                class="w-full sm:w-44 lg:max-xl:w-36"
                name="lanes"
                :label="$t('work:board.lanes')"
                :errors="{}"
                :options="
                    LANES.map((v) => ({
                        value: v,
                        text: $t(`work:board.by_${v}`),
                    }))
                "
                @update:model-value="
                    view = { ...view, lanes: $event as View['lanes'] }
                "
            />
            <Button
                v-if="filtered"
                variant="ghost"
                data-test="clear-quick"
                @click="quick = { ...NO_QUICK }"
                >{{ $t('work:board.clear') }}</Button
            >
            <Button
                variant="outline"
                class="ms-auto"
                :aria-expanded="open"
                :aria-controls="id"
                data-test="board-view"
                @click="open = !open"
                ><SlidersHorizontal class="size-4" aria-hidden="true" />{{
                    $t('work:view.show')
                }}</Button
            >
        </div>
        <div
            v-show="open"
            :id="id"
            class="space-y-3 rounded-lg border bg-card p-4 text-sm"
        >
            <fieldset class="flex flex-wrap gap-x-4 gap-y-2">
                <legend class="mb-2 font-medium">
                    {{ $t('work:view.fields') }}
                </legend>
                <label
                    v-for="field in FIELDS"
                    :key="field"
                    class="flex items-center gap-2"
                >
                    <input
                        type="checkbox"
                        class="size-4 accent-primary"
                        :checked="view.fields.includes(field)"
                        :data-test="`show-${field}`"
                        @change="show(field, $event)"
                    />{{ $t(`work:view.field.${field}`) }}
                </label>
            </fieldset>
            <div class="flex flex-wrap items-end gap-4">
                <SelectField
                    :model-value="view.colour"
                    class="w-full sm:w-56"
                    name="colour"
                    :label="$t('work:view.colour')"
                    :errors="{}"
                    :options="
                        COLOURS.map((c) => ({
                            value: c,
                            text: $t(`work:view.colour_${c}`),
                        }))
                    "
                    @update:model-value="
                        view = { ...view, colour: $event as View['colour'] }
                    "
                />
                <label class="flex items-center gap-2 pb-2">
                    <input
                        type="checkbox"
                        class="size-4 accent-primary"
                        :checked="view.compact"
                        data-test="compact"
                        @change="
                            view = {
                                ...view,
                                compact: ($event.target as HTMLInputElement)
                                    .checked,
                            }
                        "
                    />{{ $t('work:view.compact') }}
                </label>
                <label class="flex items-center gap-2 pb-2">
                    <input
                        type="checkbox"
                        class="size-4 accent-primary"
                        :checked="view.wide"
                        data-test="wide"
                        @change="
                            view = {
                                ...view,
                                wide: ($event.target as HTMLInputElement)
                                    .checked,
                            }
                        "
                    />{{ $t('work:view.wide') }}
                </label>
            </div>
            <div v-if="shared || manage" class="flex flex-wrap gap-2">
                <Button
                    v-if="shared"
                    size="sm"
                    variant="outline"
                    data-test="team-view"
                    @click="emit('team')"
                    >{{ $t('work:view.team') }}</Button
                >
                <template v-if="manage">
                    <Button
                        size="sm"
                        variant="outline"
                        data-test="share-view"
                        @click="emit('share')"
                        >{{ $t('work:view.share') }}</Button
                    >
                    <Button
                        v-if="shared"
                        size="sm"
                        variant="ghost"
                        data-test="unshare-view"
                        @click="emit('unshare')"
                        >{{ $t('work:view.unshare') }}</Button
                    >
                </template>
            </div>
            <p class="text-muted-foreground">
                {{ $t('work:view.kept') }}
                <template v-if="shared || manage">{{
                    $t('work:view.team_note')
                }}</template>
            </p>
        </div>
    </div>
</template>

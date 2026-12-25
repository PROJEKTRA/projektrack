<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import type { Chosen, Offer } from '@/types/invitation';

/* S-1789: what a module adds to an invitation, one row for each choice, for example a project and the role in it. */
const props = defineProps<{ name: string; offer: Offer; error?: string }>();
const chosen = defineModel<Chosen[]>({ required: true });

const free = computed(() =>
    props.offer.items.filter(
        (item) => !chosen.value.some((row) => row.id === item.value),
    ),
);
const itemOf = (id: string) => props.offer.items.find((i) => i.value === id);

function add(): void {
    const item = free.value[0];
    if (item) {
        chosen.value = [
            ...chosen.value,
            { id: item.value, role: item.options[0]?.value ?? '' },
        ];
    }
}

function change(index: number, row: Chosen): void {
    const options = itemOf(row.id)?.options ?? [];
    // Another project may not offer the role chosen before.
    const role = options.some((o) => o.value === row.role)
        ? row.role
        : (options[0]?.value ?? '');
    chosen.value = chosen.value.map((old, i) =>
        i === index ? { id: row.id, role } : old,
    );
}
</script>

<template>
    <fieldset class="space-y-3 sm:col-span-2" :data-test="`choice-${name}`">
        <legend class="mb-1 text-sm font-medium">{{ $t(offer.label) }}</legend>
        <div
            v-for="(row, i) in chosen"
            :key="row.id"
            class="grid grid-cols-[1fr_1fr_auto] items-end gap-2"
        >
            <SelectField
                :model-value="row.id"
                :name="`${name}_${i}`"
                :label="$t(offer.label)"
                :errors="{}"
                :options="
                    offer.items.filter(
                        (item) =>
                            item.value === row.id ||
                            !chosen.some((other) => other.id === item.value),
                    )
                "
                @update:model-value="(id: string) => change(i, { ...row, id })"
            />
            <SelectField
                :model-value="row.role"
                :name="`${name}_${i}_role`"
                :label="$t(offer.option)"
                :errors="{}"
                :options="itemOf(row.id)?.options ?? []"
                @update:model-value="
                    (role: string) => change(i, { ...row, role })
                "
            />
            <Button
                type="button"
                size="icon"
                variant="ghost"
                :aria-label="`${$t('core:users.remove_choice')}: ${itemOf(row.id)?.text ?? ''}`"
                @click="chosen = chosen.filter((_, index) => index !== i)"
                ><X class="size-4" aria-hidden="true"
            /></Button>
        </div>
        <Button
            v-if="free.length > 0"
            type="button"
            size="sm"
            variant="outline"
            :data-test="`add-${name}`"
            @click="add"
            ><Plus class="size-4" aria-hidden="true" />{{
                $t(offer.add)
            }}</Button
        >
        <InputError :message="error" />
    </fieldset>
</template>

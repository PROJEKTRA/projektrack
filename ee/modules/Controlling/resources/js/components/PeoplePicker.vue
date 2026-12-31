<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed, ref } from 'vue';
import { Input } from '@/components/ui/input';

/** Choosing colleagues by name (S-1922, S-1924). */
const props = defineProps<{
    legend: string;
    people: { id: string; name: string }[];
}>();
const chosen = defineModel<string[]>({ required: true });

const search = ref('');
// Those chosen stay in sight, whatever is searched for.
const found = computed(() =>
    props.people.filter(
        (one) =>
            chosen.value.includes(one.id) ||
            one.name
                .toLocaleLowerCase()
                .includes(search.value.trim().toLocaleLowerCase()),
    ),
);
</script>

<template>
    <fieldset class="space-y-1">
        <legend class="mb-1 text-sm font-medium">{{ legend }}</legend>
        <Input
            v-if="people.length > 5"
            v-model="search"
            type="search"
            class="max-w-80"
            :aria-label="$t('controlling:share.search')"
            :placeholder="$t('controlling:share.search')"
            data-test="search"
        />
        <div class="max-h-72 overflow-y-auto rounded-md border px-3 py-2">
            <label
                v-for="one in found"
                :key="one.id"
                class="flex items-center gap-2 py-0.5 text-sm pointer-coarse:min-h-10"
                data-test="person"
                ><input
                    v-model="chosen"
                    type="checkbox"
                    class="size-4"
                    :value="one.id"
                /><bdi>{{ one.name }}</bdi></label
            >
        </div>
    </fieldset>
</template>

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { useShortcuts } from '@/lib/shortcuts';
import { filterFields } from '../filters';
import type { Choices } from '../types';

/** Finds requests across all queues (S-1979). The choices sit in the address, so a list can be kept as a view. */
const props = defineProps<{
    filters: Record<string, string>;
    choices: Choices;
    /** What the file holds: the queue or the filters that are shown now. */
    shown: Record<string, string>;
}>();

const form = ref<Record<string, string>>({});
const PARTS = ['sort', 'older'];
const fields = computed(() => filterFields(props.choices, false));
watch(
    () => props.filters,
    (now) => {
        form.value = Object.fromEntries(
            ['q', ...PARTS, ...fields.value.map((f) => f.name)].map((p) => [
                p,
                now[p] ?? '',
            ]),
        );
    },
    { immediate: true },
);
const more = computed(() =>
    Object.keys(props.filters).some((part) => part !== 'q'),
);
const search = ref<HTMLElement | null>(null);

useShortcuts({
    '/': {
        text: 'servicedesk:keys.search',
        run: () =>
            search.value?.querySelector<HTMLElement>('input[name=q]')?.focus(),
    },
});

function apply(): void {
    router.get(
        DeskController.index.url(),
        Object.fromEntries(
            Object.entries(form.value).filter(([, value]) => value !== ''),
        ),
        { preserveScroll: true },
    );
}
</script>

<template>
    <form
        ref="search"
        class="space-y-3 rounded-lg border p-4"
        data-test="find"
        @submit.prevent="apply"
    >
        <div class="flex flex-wrap items-end gap-2">
            <TextField
                v-model="form.q"
                class="min-w-60 flex-1"
                name="q"
                type="search"
                :maxlength="100"
                :label="$t('servicedesk:find.label')"
                :errors="{}"
            />
            <Button type="submit" variant="secondary">{{
                $t('core:list.apply')
            }}</Button>
            <Button
                v-if="Object.keys(filters).length > 0"
                type="button"
                variant="ghost"
                data-test="clear-filters"
                @click="router.visit(DeskController.index.url())"
                >{{ $t('core:list.clear') }}</Button
            >
            <Button as-child variant="ghost"
                ><a
                    :href="
                        DeskController.exportMethod.url({
                            query: { ...shown, format: 'csv' },
                        })
                    "
                    data-test="export-list"
                    >{{ $t('core:list.export') }}</a
                ></Button
            >
        </div>
        <details :open="more" data-test="more-filters">
            <summary
                class="cursor-pointer py-1 text-sm font-medium text-muted-foreground pointer-coarse:py-3"
            >
                {{ $t('core:list.more') }}
            </summary>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <SelectField
                    v-for="f in fields"
                    :key="f.name"
                    v-model="form[f.name]"
                    :name="f.name"
                    :label="f.label"
                    :errors="{}"
                    :options="f.options"
                />
                <SelectField
                    v-model="form.older"
                    name="older"
                    :label="$t('servicedesk:find.older')"
                    :errors="{}"
                    :options="[
                        { value: '', text: t('servicedesk:filter.any') },
                        ...['1', '3', '7', '14', '30', '90'].map((days) => ({
                            value: days,
                            text: t('servicedesk:find.days', {
                                count: Number(days),
                            }),
                        })),
                    ]"
                />
                <SelectField
                    v-model="form.sort"
                    name="sort"
                    :label="$t('servicedesk:sort.label')"
                    :errors="{}"
                    :options="
                        ['', 'oldest', 'priority', 'due'].map((s) => ({
                            value: s,
                            text: t(`servicedesk:sort.${s || 'newest'}`),
                        }))
                    "
                />
            </div>
        </details>
    </form>
</template>

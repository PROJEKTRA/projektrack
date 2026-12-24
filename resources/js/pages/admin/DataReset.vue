<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import DataResetController from '@/actions/App/Http/Controllers/Admin/DataResetController';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

/*
 * S-1743, slice 1: what a reset would delete and keep. Nothing here deletes anything.
 */
const props = defineProps<{
    areas: { key: string; needs: string[] }[];
    people: {
        id: string;
        name: string;
        email: string;
        admin: boolean;
        self: boolean;
    }[];
    choice: { keep_areas: string[]; keep_users: string[] };
    preview: {
        areas: { key: string; rows: number; reason: string | null }[];
        kept_people: number;
        deleted_people: number;
    } | null;
}>();

const form = useForm({
    keep_areas: [...props.choice.keep_areas],
    keep_users: [...props.choice.keep_users],
});

function show(): void {
    form.post(DataResetController.preview.url(), { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('core:data_reset.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('core:data_reset.title')"
            :description="$t('core:data_reset.preview_only')"
        />

        <form class="space-y-6" @submit.prevent="show">
            <fieldset class="space-y-2" data-test="keep-areas">
                <legend class="font-semibold">
                    {{ $t('core:data_reset.keep_areas') }}
                </legend>
                <label
                    v-for="a in areas"
                    :key="a.key"
                    class="flex items-center gap-2 text-sm"
                    ><input
                        v-model="form.keep_areas"
                        type="checkbox"
                        :value="a.key"
                    />{{ $t(`core:data_reset.area.${a.key}`) }}</label
                >
            </fieldset>

            <fieldset class="space-y-2" data-test="keep-people">
                <legend class="font-semibold">
                    {{ $t('core:data_reset.keep_people') }}
                </legend>
                <label
                    v-for="p in people"
                    :key="p.id"
                    class="flex flex-wrap items-center gap-2 text-sm"
                >
                    <!-- The one who asks and every administrator always stay. -->
                    <input
                        v-if="p.admin || p.self"
                        type="checkbox"
                        checked
                        disabled
                    />
                    <input
                        v-else
                        v-model="form.keep_users"
                        type="checkbox"
                        :value="p.id"
                    />
                    <bdi>{{ p.name }}</bdi>
                    <bdi class="text-muted-foreground">{{ p.email }}</bdi>
                    <Badge v-if="p.admin" variant="secondary">{{
                        $t('core:data_reset.administrator')
                    }}</Badge>
                </label>
            </fieldset>

            <Button
                type="submit"
                :disabled="form.processing"
                data-test="show-preview"
                >{{ $t('core:data_reset.show') }}</Button
            >
        </form>

        <section v-if="preview" class="space-y-2" data-test="preview">
            <p class="text-sm">
                {{
                    $t('core:data_reset.people_summary', {
                        kept: preview.kept_people,
                        deleted: preview.deleted_people,
                    })
                }}
            </p>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('core:data_reset.column.area') }}
                            </th>
                            <th scope="col" class="px-3 py-2 text-end">
                                {{ $t('core:data_reset.column.records') }}
                            </th>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('core:data_reset.column.outcome') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="a in preview.areas"
                            :key="a.key"
                            class="border-t"
                            :data-test="`area-${a.key}`"
                        >
                            <td class="px-3 py-2">
                                {{ $t(`core:data_reset.area.${a.key}`) }}
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                {{ a.rows }}
                            </td>
                            <td
                                class="px-3 py-2"
                                :class="a.reason ? '' : 'text-destructive'"
                            >
                                {{
                                    $t(
                                        `core:data_reset.reason.${a.reason ?? 'delete'}`,
                                    )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

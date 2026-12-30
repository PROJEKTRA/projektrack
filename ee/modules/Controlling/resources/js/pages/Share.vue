<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DashboardController from '@/actions/Modules/Controlling/Http/DashboardController';
import ShareController from '@/actions/Modules/Controlling/Http/ShareController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/i18n/strings';

/** Sharing an own dashboard (S-1922): its cards and filters, never a number. */
const props = defineProps<{
    dashboard: { id: string; name: string };
    with: { everybody: boolean; departments: string[]; people: string[] };
    without: {
        people: number;
        counted: number;
        cards: { name: string; without: number }[];
    };
    departments: { id: string; name: string }[];
    people: { id: string; name: string }[];
}>();

defineOptions({
    layout: (page: { dashboard: { id: string; name: string } }) => ({
        breadcrumbs: [
            {
                title: page.dashboard.name,
                href: DashboardController.show(page.dashboard.id),
            },
            {
                title: t('controlling:share.title'),
                href: ShareController.edit(page.dashboard.id),
            },
        ],
    }),
});

const form = useForm({
    everybody: props.with.everybody,
    departments: [...props.with.departments],
    people: [...props.with.people],
});

const search = ref('');
// Those chosen stay in sight, whatever is searched for.
const found = computed(() =>
    props.people.filter(
        (one) =>
            form.people.includes(one.id) ||
            one.name
                .toLocaleLowerCase()
                .includes(search.value.trim().toLocaleLowerCase()),
    ),
);

function save(): void {
    form.submit(ShareController.update(props.dashboard.id), {
        preserveScroll: true,
    });
}

function end(): void {
    form.everybody = false;
    form.departments = [];
    form.people = [];
    save();
}
</script>

<template>
    <Head :title="$t('controlling:share.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:share.title_of', { name: dashboard.name })"
            :description="$t('controlling:share.help')"
        />
        <form class="space-y-6" @submit.prevent="save">
            <label
                class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
                ><input
                    v-model="form.everybody"
                    type="checkbox"
                    class="size-4"
                    data-test="everybody"
                />{{ $t('controlling:share.everybody') }}</label
            >
            <template v-if="!form.everybody">
                <fieldset v-if="departments.length" class="space-y-1">
                    <legend class="mb-1 text-sm font-medium">
                        {{ $t('controlling:share.departments') }}
                    </legend>
                    <label
                        v-for="one in departments"
                        :key="one.id"
                        class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
                        ><input
                            v-model="form.departments"
                            type="checkbox"
                            class="size-4"
                            :value="one.id"
                        /><bdi>{{ one.name }}</bdi></label
                    >
                    <InputError :message="form.errors.departments" />
                </fieldset>
                <fieldset class="space-y-1">
                    <legend class="mb-1 text-sm font-medium">
                        {{ $t('controlling:share.people') }}
                    </legend>
                    <Input
                        v-model="search"
                        type="search"
                        class="max-w-80"
                        :aria-label="$t('controlling:share.search')"
                        :placeholder="$t('controlling:share.search')"
                        data-test="search"
                    />
                    <div
                        class="max-h-72 overflow-y-auto rounded-md border px-3 py-2"
                    >
                        <label
                            v-for="one in found"
                            :key="one.id"
                            class="flex items-center gap-2 py-0.5 text-sm pointer-coarse:min-h-10"
                            data-test="person"
                            ><input
                                v-model="form.people"
                                type="checkbox"
                                class="size-4"
                                :value="one.id"
                            /><bdi>{{ one.name }}</bdi></label
                        >
                    </div>
                    <InputError :message="form.errors.people" />
                </fieldset>
            </template>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save"
                    >{{ $t('core:common.save') }}</Button
                >
                <Button
                    v-if="
                        props.with.everybody ||
                        props.with.departments.length ||
                        props.with.people.length
                    "
                    type="button"
                    variant="ghost"
                    :disabled="form.processing"
                    data-test="end"
                    @click="end"
                    >{{ $t('controlling:share.end') }}</Button
                >
                <Button as-child variant="ghost"
                    ><Link :href="DashboardController.show(dashboard.id)">{{
                        $t('controlling:share.back')
                    }}</Link></Button
                >
            </div>
        </form>

        <section
            v-if="without.people > 0"
            class="space-y-1 rounded-card border bg-card p-4 text-sm"
            data-test="without"
        >
            <p>
                {{ $t('controlling:share.reach', { count: without.people }) }}
            </p>
            <template v-if="without.cards.length">
                <p>{{ $t('controlling:share.without') }}</p>
                <ul class="list-disc ps-5">
                    <li v-for="card in without.cards" :key="card.name">
                        {{
                            $t('controlling:share.without_card', {
                                name: card.name,
                                count: card.without,
                            })
                        }}
                    </li>
                </ul>
            </template>
            <p v-if="without.counted < without.people">
                {{
                    $t('controlling:share.counted', { count: without.counted })
                }}
            </p>
        </section>
    </div>
</template>

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import GoalController from '@/actions/Modules/Product/Http/GoalController';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import FormDialog from '@/components/FormDialog.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import CheckList from '../components/CheckList.vue';
import ProductDialog from '../components/ProductDialog.vue';
import ProductHead from '../components/ProductHead.vue';
import ProgressBar from '../components/ProgressBar.vue';
import type {
    Errors,
    Goal,
    Initiative,
    Named,
    Product,
    Release,
} from '../types';

const props = defineProps<{
    product: Product;
    may: { manage: boolean; share: boolean };
    goals: Goal[];
    initiatives: Initiative[];
    releases: Release[];
    projects?: Named[];
    people?: Named[];
    colors?: string[];
    measures?: string[];
    needs?: string[];
}>();

defineOptions({
    layout: (page: { product: Product }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
        ],
    }),
});

const editing = ref(false);
const choosing = ref(false);
const form = useForm({ projects: [] as string[] });

function choose(): void {
    form.clearErrors();
    form.projects = props.product.projects.map((p) => p.id);
    choosing.value = true;
}

function keep(): void {
    form.put(ProductController.projects.url(props.product.id), {
        preserveScroll: true,
        onSuccess: () => (choosing.value = false),
    });
}

function close(closed: boolean): void {
    if (!closed || window.confirm(t('product:close_ask'))) {
        router.put(
            ProductController.close.url(props.product.id),
            { closed },
            { preserveScroll: true },
        );
    }
}

/** Where the product stands, in the order in which a plan is made. */
const parts = computed(() => {
    const id = props.product.id;

    return [
        {
            key: 'goals',
            title: t('product:overview.goals'),
            none: t('product:overview.no_goals'),
            href: GoalController.index.url(id),
            rows: props.goals.map((g) => ({
                id: g.id,
                title: g.title,
                day: g.ends_on,
                progress: g.progress,
                href: `${GoalController.index.url(id)}#goal-${g.id}`,
            })),
        },
        {
            key: 'initiatives',
            title: t('product:overview.initiatives'),
            none: t('product:overview.no_initiatives'),
            href: InitiativeController.index.url(id),
            rows: props.initiatives.map((i) => ({
                id: i.id,
                title: i.title,
                day: i.ends_on,
                progress: i.progress,
                href: InitiativeController.initiative.url([id, i.id]),
            })),
        },
        {
            key: 'releases',
            title: t('product:overview.releases'),
            none: t('product:overview.no_releases'),
            href: ReleaseController.index.url(id),
            rows: props.releases.map((r) => ({
                id: r.id,
                title: r.label,
                day: r.planned_on,
                progress: r.progress,
                href: ReleaseController.release.url([id, r.id]),
            })),
        },
    ];
});
</script>

<template>
    <Head :title="product.name" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="overview">
            <template v-if="may.manage">
                <template v-if="product.state === 'active'">
                    <Button
                        variant="secondary"
                        data-test="edit-product"
                        @click="editing = true"
                        >{{ $t('product:edit') }}</Button
                    >
                    <Button
                        variant="ghost"
                        data-test="close-product"
                        @click="close(true)"
                        >{{ $t('product:close') }}</Button
                    >
                </template>
                <p
                    v-else-if="product.outside && !may.share"
                    class="max-w-md text-sm text-muted-foreground"
                >
                    {{ $t('product:outside.locked') }}
                </p>
                <Button
                    v-else
                    variant="secondary"
                    data-test="open-product"
                    @click="close(false)"
                    >{{ $t('product:open') }}</Button
                >
            </template>
        </ProductHead>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-6">
                <p
                    v-if="product.description"
                    class="whitespace-pre-line"
                    dir="auto"
                >
                    {{ product.description }}
                </p>
                <section
                    v-for="part in parts"
                    :key="part.key"
                    class="space-y-2"
                    :data-test="`now-${part.key}`"
                >
                    <h2 class="text-lg">
                        <Link
                            :href="part.href"
                            class="underline-offset-4 hover:underline"
                            >{{ part.title }}</Link
                        >
                    </h2>
                    <ul
                        v-if="part.rows.length"
                        class="divide-y rounded-card border bg-card"
                    >
                        <li
                            v-for="row in part.rows"
                            :key="row.id"
                            class="relative grid gap-3 px-5 py-4 focus-within:ring-2 focus-within:ring-ring hover:bg-muted/40 md:grid-cols-[minmax(0,1fr)_16rem] md:items-center"
                        >
                            <div class="min-w-0 space-y-1">
                                <Link
                                    :href="row.href"
                                    class="font-medium outline-hidden after:absolute after:inset-0"
                                    ><bdi>{{ row.title }}</bdi></Link
                                >
                                <p
                                    v-if="row.day"
                                    class="text-sm text-muted-foreground"
                                >
                                    {{
                                        $t('product:overview.until', {
                                            day: formatDay(row.day),
                                        })
                                    }}
                                </p>
                            </div>
                            <ProgressBar :progress="row.progress" />
                        </li>
                    </ul>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ part.none }}
                    </p>
                </section>
            </div>
            <aside
                class="space-y-5 self-start rounded-card border bg-card p-5 text-sm"
            >
                <div>
                    <h2 class="text-muted-foreground">
                        {{ $t('product:field.responsible') }}
                    </h2>
                    <p>
                        <bdi>{{
                            product.responsible?.name ?? $t('product:nobody')
                        }}</bdi>
                    </p>
                </div>
                <div>
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-muted-foreground">
                            {{ $t('product:field.projects') }}
                        </h2>
                        <Button
                            v-if="may.manage && product.state === 'active'"
                            size="sm"
                            variant="ghost"
                            data-test="choose-projects"
                            @click="choose"
                            >{{ $t('product:choose_projects') }}</Button
                        >
                    </div>
                    <ul v-if="product.projects.length" class="space-y-1">
                        <li v-for="p in product.projects" :key="p.id">
                            <bdi>{{ p.name }}</bdi>
                        </li>
                    </ul>
                    <p v-else>{{ $t('product:no_projects') }}</p>
                </div>
            </aside>
        </div>
    </div>

    <template v-if="may.manage">
        <ProductDialog
            v-model:open="editing"
            :product="product"
            :projects="projects ?? []"
            :people="people ?? []"
            :colors="colors ?? []"
            :measures="measures ?? []"
            :needs="needs ?? []"
            self=""
            :share="may.share"
        />
        <FormDialog
            v-model:open="choosing"
            :title="$t('product:choose_projects')"
            :description="$t('product:projects_hint')"
            :save="$t('core:common.save')"
            :processing="form.processing"
            @submit="keep"
        >
            <CheckList
                v-model="form.projects"
                class="sm:col-span-2"
                :label="$t('product:field.projects')"
                :options="projects ?? []"
                :error="(form.errors as Errors).projects"
            />
        </FormDialog>
    </template>
</template>

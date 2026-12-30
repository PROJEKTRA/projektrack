<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Milestone } from '@lucide/vue';
import { computed } from 'vue';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import RoadmapController from '@/actions/Modules/Product/Http/RoadmapController';
import RoadmapShareController from '@/actions/Modules/Product/Http/RoadmapShareController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SavedViews from '@/components/SavedViews.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Zoom } from '@/lib/gantt';
import type { SavedViewsBar } from '@/types/savedViews';
import HorizonBoard from '../components/HorizonBoard.vue';
import ProductHead from '../components/ProductHead.vue';
import RoadmapTime from '../components/RoadmapTime.vue';
import type {
    Heading as ProductHeading,
    Initiative,
    Named,
    RoadmapRelease,
} from '../types';

const props = defineProps<{
    filters: Record<string, string>;
    /** The product when there is one; null for all of them. */
    product: ProductHeading | null;
    products: ProductHeading[];
    initiatives: Initiative[];
    releases: RoadmapRelease[];
    goals: Named[];
    people: Named[];
    may: { manage: boolean; share: boolean };
    today: string;
    saved: SavedViewsBar;
}>();

defineOptions({
    layout: (page: { product: ProductHeading | null }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            ...(page.product
                ? [
                      {
                          title: page.product.name,
                          href: ProductController.overview(page.product.id),
                      },
                  ]
                : []),
            {
                title: t('product:roadmap.title'),
                href: RoadmapController.index(),
            },
        ],
    }),
});

const shares = computed(() =>
    RoadmapShareController.index.url({
        query: { product: props.product?.id },
    }),
);
const view = computed(() => props.filters.view ?? 'time');
const zoom = computed(() => (props.filters.zoom ?? 'month') as Zoom);
const several = computed(() => props.product === null);
const states = computed(() =>
    Object.fromEntries(props.products.map((p) => [p.id, p.state])),
);
const editable = (i: Initiative) =>
    props.may.manage &&
    states.value[i.product.id] === 'active' &&
    // Who may not share leaves what stands outside where it is.
    (props.may.share || !i.outside);
const filtered = computed(() =>
    ['goal', 'person', 'state'].some((k) => props.filters[k]),
);
const nothing = computed(
    () => props.initiatives.length + props.releases.length === 0,
);

function show(change: Record<string, string>): void {
    const next = Object.fromEntries(
        Object.entries({ ...props.filters, ...change }).filter(
            ([, v]) => v !== '',
        ),
    );

    // The goals of another product are no filter for this one.
    if ('product' in change) {
        delete next.goal;
    }

    router.get(RoadmapController.index.url(), next, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

const choices = computed(() => [
    {
        name: 'product',
        label: t('product:roadmap.product'),
        all: t('product:roadmap.all_products'),
        options: props.products,
    },
    {
        name: 'goal',
        label: t('product:field.goal_id'),
        all: t('product:roadmap.all'),
        options: props.goals,
    },
    {
        name: 'state',
        label: t('product:field.state'),
        all: t('product:roadmap.all'),
        options: ['planned', 'in_progress', 'done', 'dropped'].map((s) => ({
            id: s,
            name: t(`product:initiative.state.${s}`),
        })),
    },
    {
        name: 'person',
        label: t('product:field.responsible'),
        all: t('product:roadmap.all'),
        options: props.people,
    },
]);

function place(initiative: Initiative, data: Record<string, string | null>) {
    router.put(
        InitiativeController.place.url([initiative.product.id, initiative.id]),
        data,
        { preserveScroll: true, preserveState: true },
    );
}
</script>

<template>
    <Head
        :title="
            product
                ? `${$t('product:roadmap.title')}: ${product.name}`
                : $t('product:roadmap.title')
        "
    />

    <div class="space-y-5 px-4 py-6">
        <ProductHead v-if="product" :product="product" current="roadmap">
            <Button v-if="may.share" variant="secondary" as-child>
                <Link :href="shares" data-test="share">{{
                    $t('product:share.title')
                }}</Link>
            </Button>
        </ProductHead>
        <div v-else class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                class="mb-0"
                :title="$t('product:roadmap.title')"
                :description="$t('product:roadmap.description')"
            />
            <Button v-if="may.share" variant="secondary" as-child>
                <Link :href="shares" data-test="share">{{
                    $t('product:share.title')
                }}</Link>
            </Button>
        </div>

        <SavedViews :saved="saved" :address="filters" />

        <div class="flex flex-wrap items-end gap-3 print:hidden">
            <div
                class="flex gap-1 rounded-lg border p-1"
                role="group"
                :aria-label="$t('product:roadmap.view')"
            >
                <Button
                    v-for="v in ['time', 'columns']"
                    :key="v"
                    size="sm"
                    :variant="view === v ? 'secondary' : 'ghost'"
                    :aria-pressed="view === v"
                    :data-test="`view-${v}`"
                    @click="show({ view: v === 'time' ? '' : v })"
                    >{{ $t(`product:roadmap.view_${v}`) }}</Button
                >
            </div>
            <div
                v-if="view === 'time'"
                class="flex gap-1 rounded-lg border p-1"
                role="group"
                :aria-label="$t('product:roadmap.zoom')"
            >
                <Button
                    v-for="z in ['month', 'quarter']"
                    :key="z"
                    size="sm"
                    :variant="zoom === z ? 'secondary' : 'ghost'"
                    :aria-pressed="zoom === z"
                    :data-test="`zoom-${z}`"
                    @click="show({ zoom: z === 'month' ? '' : z })"
                    >{{ $t(`product:roadmap.zoom_${z}`) }}</Button
                >
            </div>
            <SelectField
                v-else
                class="w-40"
                name="lanes"
                :model-value="filters.lanes ?? ''"
                :label="$t('product:roadmap.lanes')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('product:roadmap.lane.none') },
                    ...['goal', 'product', 'team', 'person'].map((l) => ({
                        value: l,
                        text: $t(`product:roadmap.lane.${l}`),
                    })),
                ]"
                @update:model-value="show({ lanes: String($event) })"
            />
            <SelectField
                v-for="c in choices"
                :key="c.name"
                class="w-40"
                :name="c.name"
                :model-value="filters[c.name] ?? ''"
                :label="c.label"
                :errors="{}"
                :options="[
                    { value: '', text: c.all },
                    ...c.options.map((o) => ({ value: o.id, text: o.name })),
                ]"
                @update:model-value="show({ [c.name]: String($event) })"
            />
        </div>

        <EmptyState
            v-if="nothing"
            :title="
                filtered
                    ? $t('product:roadmap.no_match')
                    : $t('product:roadmap.empty')
            "
            :description="
                filtered || !may.manage
                    ? undefined
                    : $t('product:roadmap.empty_hint')
            "
            :icon="Milestone"
        >
            <Button v-if="may.manage && !filtered" as-child>
                <Link
                    :href="
                        product
                            ? InitiativeController.index.url(product.id)
                            : ProductController.index.url()
                    "
                    data-test="first-step"
                    >{{
                        product
                            ? $t('product:initiative.create')
                            : $t('product:title')
                    }}</Link
                >
            </Button>
        </EmptyState>
        <RoadmapTime
            v-else-if="view === 'time'"
            :initiatives="initiatives"
            :releases="releases"
            :products="products"
            :several="several"
            :zoom="zoom"
            :today="today"
            :editable="editable"
            @days="
                (i, start, end) => place(i, { starts_on: start, ends_on: end })
            "
        />
        <HorizonBoard
            v-else
            :initiatives="initiatives"
            :lanes="filters.lanes ?? ''"
            :several="several"
            :editable="editable"
            @place="
                (i, horizon, before) =>
                    place(i, { horizon, ...(before ? { before } : {}) })
            "
        />
    </div>
</template>

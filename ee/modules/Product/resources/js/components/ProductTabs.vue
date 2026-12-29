<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import BacklogController from '@/actions/Modules/Product/Http/BacklogController';
import GoalController from '@/actions/Modules/Product/Http/GoalController';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import RoadmapController from '@/actions/Modules/Product/Http/RoadmapController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

/** The pages of one product, in the order in which a plan is made. */
const props = defineProps<{ product: { id: string }; current: string }>();

const items = computed(() => [
    {
        key: 'overview',
        text: t('product:tab.overview'),
        href: ProductController.overview.url(props.product.id),
    },
    {
        key: 'goals',
        text: t('product:tab.goals'),
        href: GoalController.index.url(props.product.id),
    },
    {
        key: 'initiatives',
        text: t('product:tab.initiatives'),
        href: InitiativeController.index.url(props.product.id),
    },
    {
        key: 'roadmap',
        text: t('product:roadmap.title'),
        href: RoadmapController.index.url({
            query: { product: props.product.id },
        }),
    },
    {
        key: 'backlog',
        text: t('product:backlog.title'),
        href: BacklogController.index.url(props.product.id),
    },
    {
        key: 'releases',
        text: t('product:tab.releases'),
        href: ReleaseController.index.url(props.product.id),
    },
    {
        key: 'ideas',
        text: t('product:idea.title'),
        href: IdeaController.index.url(props.product.id),
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('product:title')"
    />
</template>

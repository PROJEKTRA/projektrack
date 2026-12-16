<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import PortfolioController from '@/actions/Modules/Projects/Http/PortfolioController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import TemplateController from '@/actions/Modules/Projects/Http/TemplateController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{
    current: 'projects' | 'portfolio' | 'templates';
    canEdit: boolean;
}>();

const items = computed(() => [
    {
        key: 'projects',
        text: t('projects:title'),
        href: ProjectController.index(),
    },
    {
        key: 'portfolio',
        text: t('projects:portfolio.title'),
        href: PortfolioController.index(),
    },
    {
        key: 'templates',
        text: t('projects:templates.title'),
        href: TemplateController.index(),
        show: props.canEdit,
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('projects:title')"
    />
</template>

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import ProjectListTabs from '../components/ProjectListTabs.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, useTemplateRef } from 'vue';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import TemplateController from '@/actions/Modules/Projects/Http/TemplateController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ProjectDialog from '../components/ProjectDialog.vue';
import type { Option, ProjectFormMeta, TemplateCard } from '../types';

const props = defineProps<{
    templates: TemplateCard[];
    form: ProjectFormMeta;
    people?: Option[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: t('projects:templates.title'),
                href: TemplateController.index(),
            },
        ],
    }),
});

const groups = computed(() =>
    ['own', 'customer', 'team', 'product', 'business']
        .map((category) => ({
            category,
            cards: props.templates.filter((x) => x.category === category),
        }))
        .filter((g) => g.cards.length > 0),
);

const chosen = ref<TemplateCard | null>(null);
const open = ref(false);

function use(card: TemplateCard): void {
    chosen.value = card;
    open.value = true;
}

function remove(card: TemplateCard): void {
    if (window.confirm(t('projects:templates.confirm', { name: card.name }))) {
        router.delete(TemplateController.destroy.url(card.key), {
            preserveScroll: true,
        });
    }
}

const upload = useForm<{ file: File | null }>({ file: null });
const input = useTemplateRef<HTMLInputElement>('input');

function send(e: Event): void {
    upload.file = (e.target as HTMLInputElement).files?.[0] ?? null;

    if (upload.file) {
        upload.post(TemplateController.import.url(), {
            preserveScroll: true,
            onFinish: () => {
                if (input.value) {
                    input.value.value = '';
                }
            },
        });
    }
}
</script>

<template>
    <Head :title="$t('projects:templates.title')" />

    <div class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('projects:templates.title')"
                :description="$t('projects:templates.description')"
            />
            <div>
                <input
                    ref="input"
                    type="file"
                    accept=".json,application/json"
                    class="sr-only"
                    tabindex="-1"
                    :aria-label="$t('projects:templates.import')"
                    data-test="template-file"
                    @change="send"
                />
                <Button
                    variant="outline"
                    :disabled="upload.processing"
                    @click="input?.click()"
                    >{{ $t('projects:templates.import') }}</Button
                >
                <InputError :message="upload.errors.file" />
            </div>
        </div>
        <ProjectListTabs current="templates" :can-edit="form.can.edit" />

        <section
            v-for="g in groups"
            :key="g.category"
            class="space-y-3"
            :aria-labelledby="`group-${g.category}`"
        >
            <h2 :id="`group-${g.category}`" class="text-lg font-medium">
                {{ $t(`projects:templates.category.${g.category}`) }}
            </h2>
            <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <li
                    v-for="card in g.cards"
                    :key="card.key"
                    class="flex flex-col gap-3 rounded-lg border p-4"
                >
                    <div class="grow space-y-2">
                        <h3 class="font-medium">
                            <bdi>{{ card.name }}</bdi>
                        </h3>
                        <p class="text-sm text-muted-foreground" dir="auto">
                            {{ card.description }}
                        </p>
                        <p class="text-sm">
                            {{
                                $t('projects:templates.holds', {
                                    packages: card.packages.length,
                                    milestones: card.milestones,
                                    tasks: card.tasks,
                                })
                            }}
                            {{
                                card.days > 0
                                    ? $t('projects:templates.days', {
                                          days: card.days,
                                      })
                                    : ''
                            }}
                            {{
                                card.rules > 0
                                    ? $t('projects:templates.rules', {
                                          rules: card.rules,
                                      })
                                    : ''
                            }}
                        </p>
                        <p v-if="card.team.length > 0" class="text-sm">
                            {{
                                $t('projects:team.needs', {
                                    roles: card.team
                                        .map((x) => `${x.count} × ${x.name}`)
                                        .join(', '),
                                })
                            }}
                        </p>
                        <details
                            v-if="card.packages.length > 0"
                            class="text-sm"
                        >
                            <summary
                                class="min-h-6 cursor-pointer text-link pointer-coarse:py-2.5"
                            >
                                {{ $t('projects:templates.show') }}
                            </summary>
                            <ul class="mt-2 list-disc space-y-1 ps-5">
                                <li v-for="(p, i) in card.packages" :key="i">
                                    <bdi>{{ p }}</bdi>
                                </li>
                            </ul>
                        </details>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="secondary"
                            :data-test="`use-${card.key}`"
                            @click="use(card)"
                            >{{ $t('projects:templates.use') }}</Button
                        >
                        <Button as-child size="sm" variant="outline"
                            ><a
                                :href="TemplateController.export.url(card.key)"
                                >{{ $t('projects:templates.export') }}</a
                            ></Button
                        >
                        <Button
                            v-if="card.own"
                            size="sm"
                            variant="outline"
                            @click="remove(card)"
                            >{{ $t('projects:templates.delete') }}</Button
                        >
                    </div>
                </li>
            </ul>
        </section>
    </div>

    <ProjectDialog
        v-model:open="open"
        :meta="form"
        :template="chosen ?? undefined"
        :people="people"
    />
</template>

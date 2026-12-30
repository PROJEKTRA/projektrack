<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import HealthRuleController from '@/actions/Modules/Projects/Http/HealthRuleController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

type Limits = { amber: number; red: number };
type Rule = {
    rule: string;
    /** Whether the person may see its figures, and so its limits. */
    may: boolean;
    mode: 'inherit' | 'off' | 'on' | null;
    amber: number | null;
    red: number | null;
    /** What holds in a project that says nothing itself. */
    inherited: Limits | null;
};

/** When a project is amber or red (S-1921): for the company, or for one project alone. */
const props = defineProps<{
    project: { id: string; name: string } | null;
    rules: Rule[];
}>();

defineOptions({
    layout: (page: { project: { id: string; name: string } | null }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            ...(page.project
                ? [
                      {
                          title: page.project.name,
                          href: ProjectController.show(page.project.id),
                      },
                      {
                          title: t('projects:health_rules.open'),
                          href: HealthRuleController.editProject(
                              page.project.id,
                          ),
                      },
                  ]
                : [
                      {
                          title: t('projects:health_rules.title'),
                          href: HealthRuleController.edit(),
                      },
                  ]),
        ],
    }),
});

const title = computed(() =>
    props.project
        ? t('projects:health_rules.title_project', { name: props.project.name })
        : t('projects:health_rules.title'),
);

const form = useForm({
    rules: props.rules.map((r) => ({
        rule: r.rule,
        mode: r.mode ?? 'off',
        amber: r.amber === null ? '' : String(r.amber),
        red: r.red === null ? '' : String(r.red),
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

/** Where amber and red begin: from a limit, above it or below it. */
const EDGES: Record<string, [string, string]> = {
    hours: ['from', 'above'],
    budget: ['from', 'above'],
    margin: ['below', 'below'],
    milestones: ['from', 'from'],
    packages: ['from', 'from'],
    completion: ['above', 'above'],
};
const unit = (rule: string) =>
    ['milestones', 'packages'].includes(rule)
        ? t('projects:health_rules.days')
        : '%';
const label = (rule: string, colour: 'amber' | 'red') =>
    t(
        `projects:health_rules.${colour}.${EDGES[rule][colour === 'amber' ? 0 : 1]}`,
        { unit: unit(rule) },
    );

function modes(rule: Rule): { value: string; text: string }[] {
    const inherit = props.project
        ? t('projects:health_rules.mode_company', {
              limits: rule.inherited
                  ? t('projects:health_rules.limits', rule.inherited)
                  : t('projects:health_rules.none'),
          })
        : rule.rule === 'hours'
          ? t('projects:health_rules.mode_own')
          : null;

    return [
        ...(inherit ? [{ value: 'inherit', text: inherit }] : []),
        { value: 'on', text: t('projects:health_rules.mode_on') },
        { value: 'off', text: t('projects:health_rules.mode_off') },
    ];
}

/** Only what the person may see is sent. */
function save(): void {
    const number = (value: string) => (value === '' ? null : Number(value));
    form.transform((data) => ({
        rules: data.rules
            .filter((_, i) => props.rules[i].may)
            .map((r) => ({
                rule: r.rule,
                mode: r.mode,
                amber: r.mode === 'on' ? number(r.amber) : null,
                red: r.mode === 'on' ? number(r.red) : null,
            })),
    })).put(
        props.project
            ? HealthRuleController.updateProject.url(props.project.id)
            : HealthRuleController.update.url(),
        { preserveScroll: true },
    );
}

/** Errors are named by the place among the rules that were sent. */
const place = (index: number) =>
    props.rules.slice(0, index).filter((r) => r.may).length;
</script>

<template>
    <Head :title="title" />

    <form class="max-w-3xl space-y-4 px-4 py-6" @submit.prevent="save">
        <Heading
            :title="title"
            :description="
                $t(
                    `projects:health_rules.description${project ? '_project' : ''}`,
                )
            "
        />

        <section
            v-for="(row, index) in form.rules"
            :key="row.rule"
            class="space-y-3 rounded-input border border-input p-3"
            :aria-labelledby="`health-${row.rule}`"
            :data-test="`health-rule-${row.rule}`"
        >
            <div>
                <h2 :id="`health-${row.rule}`" class="text-sm font-medium">
                    {{ $t(`projects:health_rules.rule.${row.rule}`) }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t(`projects:health_rules.help.${row.rule}`) }}
                </p>
            </div>
            <p v-if="!rules[index].may" class="text-sm">
                {{ $t('projects:health_rules.not_seen') }}
            </p>
            <div v-else class="grid gap-3 sm:grid-cols-[2fr_1fr_1fr]">
                <SelectField
                    v-model="row.mode"
                    :name="`rules.${place(index)}.mode`"
                    :label="$t('projects:health_rules.mode')"
                    :options="modes(rules[index])"
                    :errors="errors"
                />
                <template v-if="row.mode === 'on'">
                    <TextField
                        v-for="colour in ['amber', 'red'] as const"
                        :key="colour"
                        v-model="row[colour]"
                        :name="`rules.${place(index)}.${colour}`"
                        type="number"
                        :label="label(row.rule, colour)"
                        :errors="errors"
                        required
                    />
                </template>
            </div>
        </section>

        <Button :disabled="form.processing" data-test="save-health-rules">{{
            $t('core:common.save')
        }}</Button>
    </form>
</template>

<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import DeskTabs from '../components/DeskTabs.vue';
import KindForm from '../components/KindForm.vue';
import KindIcon from '../components/KindIcon.vue';
import LocaleTexts from '../components/LocaleTexts.vue';
import type { FormKind } from '../types';

/** Kinds of requests with the questions of their forms (S-1894). */
type Texts = Record<string, string>;
type Question = {
    id: string | null;
    kind: string;
    label: Texts;
    options: { id: string | null; label: Texts }[];
    required: boolean;
    field_id: string | null;
};
type Kind = {
    id: string;
    name: Texts;
    description: Texts;
    icon: string;
    issue_type_id: string | null;
    priority: string;
    questions: Question[];
    skills: string[];
    only_requester: boolean;
    active: boolean;
    missing: string[];
};

const props = defineProps<{
    kinds: Kind[];
    locales: { value: string; label: string }[];
    locale: string;
    taskTypes: { id: string; name: string }[];
    fields: { id: string; name: string; kind: string }[];
    priorities: string[];
    icons: string[];
    questionKinds: string[];
    questionsLimit: number;
    /** Of the people of queues. */
    skills: string[];
    settings: boolean;
    targets: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:kinds.title'),
                href: SettingsController.types(),
            },
        ],
    }),
});

const text = (texts: Texts, locale = props.locale): string =>
    texts[locale] || Object.values(texts).find((x) => x) || '';
const language = (locale: string) =>
    props.locales.find((l) => l.value === locale)?.label ?? locale;

const open = ref(false);
const editing = ref<string | null>(null);
const form = useForm({
    name: {} as Texts,
    description: {} as Texts,
    icon: props.icons[0],
    issue_type_id: '',
    priority: 'normal',
    questions: [] as Question[],
    skills: [] as string[],
    only_requester: false,
    active: true,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function start(kind: Kind | null): void {
    form.clearErrors();
    editing.value = kind?.id ?? null;
    form.name = { ...(kind?.name ?? {}) };
    form.description = { ...(kind?.description ?? {}) };
    form.icon = kind?.icon ?? props.icons[0];
    form.issue_type_id = kind?.issue_type_id ?? '';
    form.priority = kind?.priority ?? 'normal';
    form.questions = JSON.parse(JSON.stringify(kind?.questions ?? []));
    form.skills = [...(kind?.skills ?? [])];
    form.only_requester = kind?.only_requester ?? false;
    form.active = kind?.active ?? true;
    open.value = true;
}

// Own fields of a task a question can fill, by the kind of the question.
const FILLS: Record<string, string> = {
    text: 'text',
    number: 'number',
    date: 'date',
    choice: 'select',
    choices: 'multi_select',
};
const fieldsFor = (kind: string) =>
    props.fields.filter((f) => f.kind === FILLS[kind]);

function add(): void {
    form.questions.push({
        id: null,
        kind: 'text',
        label: {},
        options: [],
        required: false,
        field_id: null,
    });
    void nextTick(() =>
        document
            .querySelector<HTMLElement>(
                `[data-question="${form.questions.length - 1}"] select`,
            )
            ?.focus(),
    );
}

function move(i: number, by: number): void {
    const [question] = form.questions.splice(i, 1);
    form.questions.splice(i + by, 0, question);
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    form.transform((data) => ({
        ...data,
        issue_type_id: data.issue_type_id || null,
    }));

    if (editing.value) {
        form.put(SettingsController.updateType.url(editing.value), options);
    } else {
        form.post(SettingsController.storeType.url(), options);
    }
}

// As the customer sees it.
const preview = computed<FormKind>(() => ({
    id: null,
    name: text(form.name),
    description: text(form.description),
    icon: form.icon,
    questions: form.questions.map((q, i) => ({
        id: String(i),
        kind: q.kind,
        label: text(q.label),
        required: q.required,
        options: q.options.map((o, n) => ({
            id: String(n),
            label: text(o.label),
        })),
    })),
}));
const tried = ref<Record<string, string | string[]>>({});
const triedFiles = ref<Record<string, File[]>>({});
</script>

<template>
    <Head :title="$t('servicedesk:kinds.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:kinds.title')"
            :description="$t('servicedesk:kinds.description')"
        />
        <DeskTabs
            current="kinds"
            requests
            kinds
            :targets="targets"
            :settings="settings"
        />
        <Button data-test="new-kind" @click="start(null)">{{
            $t('servicedesk:kinds.add')
        }}</Button>
        <p v-if="kinds.length === 0">{{ $t('servicedesk:kinds.empty') }}</p>
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="k in kinds"
                :key="k.id"
                class="flex flex-wrap items-center gap-3 p-4"
                data-test="kind"
            >
                <KindIcon :icon="k.icon" />
                <div class="min-w-0 flex-1 basis-60 space-y-1">
                    <p class="font-medium">
                        <bdi>{{ text(k.name) }}</bdi>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t('servicedesk:kinds.questions', {
                                count: k.questions.length,
                            })
                        }}
                    </p>
                    <p v-if="k.missing.length > 0" class="text-sm" role="note">
                        {{
                            $t('servicedesk:kinds.missing', {
                                languages: k.missing.map(language).join(', '),
                            })
                        }}
                    </p>
                </div>
                <Badge v-if="k.only_requester" variant="outline">{{
                    $t('servicedesk:only_requester')
                }}</Badge>
                <Badge v-if="!k.active" variant="secondary">{{
                    $t('servicedesk:kinds.off')
                }}</Badge>
                <Button
                    size="sm"
                    variant="outline"
                    :aria-label="`${$t('servicedesk:kinds.edit')}: ${text(k.name)}`"
                    @click="start(k)"
                    >{{ $t('servicedesk:kinds.edit') }}</Button
                >
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="open"
        :title="
            editing ? $t('servicedesk:kinds.edit') : $t('servicedesk:kinds.add')
        "
        :save="$t('servicedesk:save')"
        :processing="form.processing"
        :steps="[
            $t('servicedesk:kinds.step_form'),
            $t('servicedesk:kinds.step_preview'),
        ]"
        @submit="save"
    >
        <LocaleTexts
            v-model="form.name"
            class="sm:col-span-2"
            name="name"
            :label="$t('servicedesk:kinds.name')"
            :locales="locales"
            :errors="errors"
            :maxlength="80"
        />
        <LocaleTexts
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('servicedesk:kinds.text')"
            :locales="locales"
            :errors="errors"
            :maxlength="255"
        />
        <SelectField
            v-model="form.icon"
            name="icon"
            :label="$t('servicedesk:kinds.icon')"
            :errors="errors"
            :options="
                icons.map((v) => ({
                    value: v,
                    text: $t(`servicedesk:kinds.icons.${v}`),
                }))
            "
        />
        <SelectField
            v-model="form.priority"
            name="priority"
            :label="$t('servicedesk:kinds.priority')"
            :errors="errors"
            :options="
                priorities.map((v) => ({
                    value: v,
                    text: $t(`work:priority.${v}`),
                }))
            "
        />
        <SelectField
            v-model="form.issue_type_id"
            class="sm:col-span-2"
            name="issue_type_id"
            :label="$t('servicedesk:kinds.task_type')"
            :errors="errors"
            :options="[
                { value: '', text: $t('servicedesk:kinds.task_type_usual') },
                ...taskTypes.map((x) => ({ value: x.id, text: x.name })),
            ]"
        />
        <fieldset class="text-sm sm:col-span-2" data-test="kind-skills">
            <legend class="font-medium">
                {{ $t('servicedesk:kinds.skills') }}
            </legend>
            <div class="flex max-h-48 flex-wrap gap-x-4 overflow-y-auto">
                <label
                    v-for="s in skills"
                    :key="s"
                    class="flex min-h-10 items-center gap-2"
                    ><input
                        v-model="form.skills"
                        type="checkbox"
                        name="skills"
                        :value="s"
                    /><bdi>{{ s }}</bdi></label
                >
            </div>
            <p class="text-muted-foreground">
                {{ $t('servicedesk:kinds.skills_hint') }}
            </p>
            <p v-if="errors.skills" class="text-destructive" role="alert">
                {{ errors.skills }}
            </p>
        </fieldset>
        <label class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="form.only_requester" type="checkbox" />{{
                $t('servicedesk:kinds.only_requester')
            }}</label
        >
        <label class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="form.active" type="checkbox" />{{
                $t('servicedesk:kinds.active')
            }}</label
        >

        <fieldset
            v-for="(q, i) in form.questions"
            :key="i"
            class="space-y-3 rounded-lg border p-3 sm:col-span-2"
            :data-question="i"
        >
            <legend class="px-1 text-sm font-medium">
                {{ $t('servicedesk:kinds.question', { number: i + 1 }) }}
            </legend>
            <SelectField
                v-model="q.kind"
                :name="`questions.${i}.kind`"
                :label="$t('servicedesk:kinds.question_kind')"
                :errors="errors"
                :options="
                    questionKinds.map((v) => ({
                        value: v,
                        text: $t(`servicedesk:kinds.kind.${v}`),
                    }))
                "
                @update:model-value="q.field_id = null"
            />
            <LocaleTexts
                v-model="q.label"
                :name="`questions.${i}.label`"
                :label="$t('servicedesk:kinds.question_text')"
                :locales="locales"
                :errors="errors"
                :maxlength="255"
            />
            <template v-if="q.kind === 'choice' || q.kind === 'choices'">
                <div
                    v-for="(o, n) in q.options"
                    :key="n"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <LocaleTexts
                        v-model="o.label"
                        :name="`questions.${i}.options.${n}.label`"
                        :label="
                            $t('servicedesk:kinds.option', { number: n + 1 })
                        "
                        :locales="locales"
                        :errors="errors"
                        :maxlength="120"
                    />
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="q.options.splice(n, 1)"
                        >{{ $t('servicedesk:kinds.remove') }}</Button
                    >
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @click="q.options.push({ id: null, label: {} })"
                    >{{ $t('servicedesk:kinds.option_add') }}</Button
                >
                <p
                    v-if="errors[`questions.${i}.options`]"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ errors[`questions.${i}.options`] }}
                </p>
            </template>
            <SelectField
                v-if="fieldsFor(q.kind).length > 0"
                :model-value="q.field_id ?? ''"
                :name="`questions.${i}.field_id`"
                :label="$t('servicedesk:kinds.field')"
                :hint="$t('servicedesk:kinds.field_hint')"
                :errors="errors"
                :options="[
                    { value: '', text: $t('servicedesk:kinds.no_field') },
                    ...fieldsFor(q.kind).map((f) => ({
                        value: f.id,
                        text: f.name,
                    })),
                ]"
                @update:model-value="q.field_id = $event || null"
            />
            <div class="flex flex-wrap items-center gap-3">
                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="q.required" type="checkbox" />{{
                        $t('servicedesk:kinds.required')
                    }}</label
                >
                <Button
                    v-if="i > 0"
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="move(i, -1)"
                    >{{ $t('servicedesk:kinds.up') }}</Button
                >
                <Button
                    v-if="i < form.questions.length - 1"
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="move(i, 1)"
                    >{{ $t('servicedesk:kinds.down') }}</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="form.questions.splice(i, 1)"
                    >{{ $t('servicedesk:kinds.remove') }}</Button
                >
            </div>
        </fieldset>
        <Button
            v-if="form.questions.length < questionsLimit"
            type="button"
            variant="outline"
            class="sm:col-span-2"
            data-test="add-question"
            @click="add"
            >{{ $t('servicedesk:kinds.question_add') }}</Button
        >

        <template #preview>
            <div class="space-y-5" data-test="preview">
                <p class="flex items-center gap-2 font-medium">
                    <KindIcon :icon="form.icon" />
                    <bdi>{{ preview.name }}</bdi>
                </p>
                <p class="text-sm text-muted-foreground">
                    <bdi>{{ preview.description }}</bdi>
                </p>
                <KindForm
                    v-model:answers="tried"
                    v-model:files="triedFiles"
                    :kind="preview"
                    :errors="{}"
                />
            </div>
        </template>
    </FormDialog>
</template>

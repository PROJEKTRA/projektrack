<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { requestJson } from '@/lib/requestJson';
import { IDEA_STATES } from '../types';
import type { Errors, Idea } from '../types';

/** Decides about an idea and shows who hears of it before anything is sent (S-2072). */
const props = defineProps<{
    productId: string;
    idea: Idea;
    note: string | null;
    notes: { release: string; texts: Record<string, string> }[];
    /** Customers who asked and whose names the person may not see. */
    hidden: number;
}>();
const open = defineModel<boolean>('open', { required: true });

type Audience = {
    people: string[];
    contacts: {
        id: string;
        name: string;
        company: string;
        reachable: boolean;
        /** Voted in the portal and did not ask. */
        voted: boolean;
        ended: boolean;
        /** Of another customer, and without a title for outside. */
        untitled: boolean;
    }[];
};

const form = useForm({
    state: 'new' as string,
    answer: '',
    internal_note: '',
    contacts: [] as string[],
});
const errors = computed(() => form.errors as Errors);
const audience = ref<Audience | null>(null);
const failed = ref(false);
const to = computed((): [string, string] => [props.productId, props.idea.id]);

watch(open, async (now) => {
    if (!now) {
        return;
    }

    form.clearErrors();
    form.state = props.idea.state;
    form.answer = props.idea.answer ?? '';
    form.internal_note = props.note ?? '';
    form.contacts = [];
    audience.value = null;
    failed.value = false;
    const answer = await requestJson<Audience>(
        'GET',
        IdeaController.audience.url(to.value),
    );

    if (answer.ok) {
        audience.value = answer.data;
    } else {
        failed.value = true;
    }
});

/** Something those who asked have not read yet. */
const news = computed(
    () =>
        form.state !== props.idea.state ||
        (form.answer.trim() !== '' &&
            form.answer.trim() !== (props.idea.answer ?? '')),
);

// Contacts are chosen when there is news for them: a changed note alone mails nobody.
watch([news, audience], ([is, who]) => {
    form.contacts = is
        ? (who?.contacts ?? [])
              .filter((c) => c.reachable && !c.voted)
              .map((c) => c.id)
        : [];
});

function toggle(id: string, on: boolean): void {
    form.contacts = on
        ? [...form.contacts, id]
        : form.contacts.filter((x) => x !== id);
}

const locale = String(usePage().props.locale ?? 'bs');

function take(texts: Record<string, string>): void {
    form.answer = (texts[locale] ?? Object.values(texts)[0] ?? '').slice(
        0,
        5000,
    );
}

function save(): void {
    form.put(IdeaController.decide.url(to.value), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('product:idea.decide')"
        :save="
            form.contacts.length
                ? $t('product:idea.save_and_mail', { n: form.contacts.length })
                : $t('core:common.save')
        "
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.state"
            class="sm:col-span-2"
            name="state"
            :label="$t('product:field.state')"
            :errors="errors"
            :options="
                IDEA_STATES.map((s) => ({
                    value: s,
                    text: $t(`product:idea.state.${s}`),
                }))
            "
        />
        <TextareaField
            v-model="form.answer"
            class="sm:col-span-2"
            name="answer"
            :label="$t('product:field.answer')"
            :errors="errors"
            :rows="4"
            :maxlength="5000"
        />
        <p class="-mt-2 text-sm text-muted-foreground sm:col-span-2">
            {{ $t('product:idea.answer_hint') }}
            <template v-if="idea.outside || idea.from_customer">{{
                $t('product:idea.read_outside')
            }}</template>
        </p>
        <div
            v-if="form.state === 'done' && notes.length"
            class="flex flex-wrap gap-2 sm:col-span-2"
        >
            <Button
                v-for="n in notes"
                :key="n.release"
                type="button"
                size="sm"
                variant="outline"
                @click="take(n.texts)"
                >{{
                    $t('product:idea.take_notes', { name: n.release })
                }}</Button
            >
        </div>
        <TextareaField
            v-model="form.internal_note"
            class="sm:col-span-2"
            name="internal_note"
            :label="$t('product:field.internal_note')"
            :errors="errors"
            :rows="2"
            :maxlength="5000"
        />
        <p class="-mt-2 text-sm text-muted-foreground sm:col-span-2">
            {{ $t('product:idea.note_hint') }}
        </p>
        <section
            class="space-y-2 rounded-lg border p-3 text-sm sm:col-span-2"
            aria-live="polite"
            data-test="audience"
        >
            <h3 class="font-medium">{{ $t('product:idea.told') }}</h3>
            <p v-if="failed" role="alert">{{ $t('product:notes.failed') }}</p>
            <p v-else-if="!news" class="text-muted-foreground">
                {{ $t('product:idea.no_news') }}
            </p>
            <template v-else-if="audience">
                <p>
                    {{ $t('product:idea.people', { n: audience.people.length })
                    }}<template v-if="audience.people.length"
                        >: <bdi>{{ audience.people.join(', ') }}</bdi></template
                    >
                </p>
                <ul v-if="audience.contacts.length" class="space-y-2">
                    <li
                        v-for="c in audience.contacts"
                        :key="c.id"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`contact-${c.id}`"
                            :model-value="form.contacts.includes(c.id)"
                            :disabled="!c.reachable"
                            @update:model-value="toggle(c.id, $event === true)"
                        />
                        <label :for="`contact-${c.id}`"
                            ><bdi>{{ c.name }}</bdi
                            >, <bdi>{{ c.company }}</bdi><template
                                v-if="c.voted"
                                >,
                                {{ $t('product:idea.voted_portal') }}</template
                            >
                            <span class="block text-muted-foreground">{{
                                c.ended
                                    ? $t('product:idea.ended')
                                    : c.untitled
                                      ? $t('product:idea.untitled')
                                      : c.reachable
                                        ? $t('product:idea.by_mail')
                                        : $t('product:idea.no_address')
                            }}</span></label
                        >
                    </li>
                </ul>
                <p v-if="hidden" class="text-muted-foreground">
                    {{ $t('product:idea.hidden_customers', { n: hidden }) }}
                </p>
            </template>
            <InputError :message="errors.contacts" />
        </section>
    </FormDialog>
</template>

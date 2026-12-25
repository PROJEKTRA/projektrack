<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import {
    Head,
    resetLayoutProps,
    router,
    setLayoutProps,
    useForm,
} from '@inertiajs/vue3';
import { onBeforeUnmount, ref, watch, watchEffect } from 'vue';
import SignUpController from '@/actions/App/Http/Controllers/Auth/SignUpController';
import CountryField from '@/components/CountryField.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { t, useStrings } from '@/i18n/strings';

const props = defineProps<{
    sent: boolean;
    languages: { value: string; label: string }[];
    texts: { terms?: string; processing?: string };
    people: number;
}>();

const { locale } = useStrings();
const again = ref(false);
const done = () => props.sent && !again.value;

watchEffect(() =>
    setLayoutProps({
        linked: false,
        title: t(done() ? 'core:sign_up.sent_title' : 'core:sign_up.title'),
        description: done()
            ? t('core:sign_up.sent')
            : t('core:sign_up.description', { count: props.people }),
    }),
);
// New strings arrive with the next page and run this once more after the change: its title must not stay.
onBeforeUnmount(resetLayoutProps);

const form = useForm({
    company: '',
    name: '',
    email: '',
    country: 'BA',
    locale: locale.value,
    accepted: false,
    // Nobody sees this field: only a program fills it in.
    website: '',
});

// The page itself in the chosen language, with what is typed already. Not
// `replace`: the new texts are loaded on a navigation only.
watch(
    () => form.locale,
    (language) =>
        router.get(
            SignUpController.create.url({ query: { language } }),
            {},
            { preserveState: true, preserveScroll: true },
        ),
);

function submit(): void {
    form.post(
        SignUpController.store.url({ query: { language: form.locale } }),
        {
            onSuccess: () => (again.value = false),
        },
    );
}
</script>

<template>
    <Head :title="$t('core:sign_up.title')" />

    <Button
        v-if="done()"
        variant="outline"
        class="w-full"
        @click="again = true"
        >{{ $t('core:sign_up.again') }}</Button
    >

    <form v-else class="space-y-5" novalidate @submit.prevent="submit">
        <SelectField
            v-model="form.locale"
            name="locale"
            :label="$t('core:sign_up.language')"
            :errors="form.errors"
            :options="languages.map((l) => ({ value: l.value, text: l.label }))"
        />
        <TextField
            v-model="form.company"
            name="company"
            :label="$t('core:sign_up.company')"
            :errors="form.errors"
            autocomplete="organization"
            :maxlength="200"
            required
        />
        <div class="grid gap-1.5">
            <CountryField
                v-model="form.country"
                name="country"
                :label="$t('core:sign_up.country')"
                :errors="form.errors"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('core:sign_up.country_hint') }}
            </p>
        </div>
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('core:sign_up.name')"
            :errors="form.errors"
            autocomplete="name"
            :maxlength="200"
            required
        />
        <TextField
            v-model="form.email"
            name="email"
            type="email"
            :label="$t('core:sign_up.email')"
            :errors="form.errors"
            autocomplete="email"
            :maxlength="254"
            required
        />
        <div class="hidden" aria-hidden="true">
            <input
                v-model="form.website"
                name="website"
                type="text"
                tabindex="-1"
                autocomplete="off"
            />
        </div>
        <div v-if="texts.terms || texts.processing" class="grid gap-1.5">
            <div class="flex items-start gap-3">
                <Checkbox
                    id="accepted"
                    v-model="form.accepted"
                    name="accepted"
                    class="mt-0.5"
                    :aria-invalid="form.errors.accepted ? true : undefined"
                />
                <Label for="accepted" class="block leading-6">
                    {{ $t('core:sign_up.accept') }}
                    <ul class="list-disc ps-5">
                        <li v-if="texts.terms">
                            <a
                                :href="texts.terms"
                                target="_blank"
                                rel="noopener"
                                class="underline"
                                >{{ $t('core:sign_up.terms') }}</a
                            >
                        </li>
                        <li v-if="texts.processing">
                            <a
                                :href="texts.processing"
                                target="_blank"
                                rel="noopener"
                                class="underline"
                                >{{ $t('core:sign_up.processing') }}</a
                            >
                        </li>
                    </ul>
                </Label>
            </div>
            <InputError :message="form.errors.accepted" />
        </div>
        <Button type="submit" class="w-full" :disabled="form.processing">
            <Spinner v-if="form.processing" />
            {{ $t('core:sign_up.submit') }}
        </Button>
    </form>
</template>

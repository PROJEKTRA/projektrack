<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ApprovalController from '@/actions/Modules/AutomationPro/Http/ApprovalController';
import { Badge } from '@/components/ui/badge';
import { t } from '@/i18n/strings';
import ApprovalQuestion from '../components/ApprovalQuestion.vue';
import ApprovalWay from '../components/ApprovalWay.vue';
import type { Approval } from '../types';

defineProps<{ approval: Approval }>();

defineOptions({
    layout: (page: { approval: Approval }) => ({
        breadcrumbs: [
            {
                title: t('automation_pro:approvals.title'),
                href: ApprovalController.index(),
            },
            {
                title: page.approval.subject,
                href: ApprovalController.show(page.approval.id),
            },
        ],
    }),
});
</script>

<template>
    <Head :title="approval.subject" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <ApprovalQuestion
            :key="approval.seen ?? approval.id"
            :approval="approval"
        >
            <p>
                <Badge variant="secondary">{{
                    $t(`automation_pro:status.${approval.status}`)
                }}</Badge>
            </p>
            <p v-if="approval.status === 'expired'" class="text-sm">
                {{ $t('automation_pro:approvals.over') }}
            </p>
        </ApprovalQuestion>
        <section class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('automation_pro:approvals.way') }}
            </h2>
            <ApprovalWay :steps="approval.steps" />
        </section>
    </div>
</template>

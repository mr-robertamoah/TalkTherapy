<script setup>
// SCRUM-534: a guardian's read-only view of a minor ward's payments (PaymentHistoryController@ward). What each payment
// was for, never what was said; no pay or refund controls. Reached from the guardian hub (GuardianshipSection).
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import PaymentHistoryList from '@/Components/PaymentHistoryList.vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    ward: { type: Object, required: true },
    payments: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    statuses: { type: Array, default: () => [] },
})

const name = computed(() => props.ward.name || `@${props.ward.username}`)
const url = computed(() => route('guardian.wards.payments', { ward: props.ward.id }))
</script>

<template>
    <Head :title="t('payments.ward.title', { name })" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight [overflow-wrap:anywhere]">{{ t('payments.ward.title', { name }) }}</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto w-full max-w-4xl px-4 space-y-4">
                <Card class="text-sm text-gray-700 space-y-3">
                    <p>{{ t('payments.ward.intro', { name }) }}</p>
                    <Link :href="route('profile.show')" class="inline-block text-indigo-700 underline hover:text-indigo-900">
                        {{ t('payments.ward.back') }}
                    </Link>
                </Card>

                <PaymentHistoryList
                    :payments="payments"
                    :filters="filters"
                    :statuses="statuses"
                    :url="url"
                    mode="ward"
                    :ward-name="name"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>

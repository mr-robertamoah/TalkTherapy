<script setup>
// SCRUM-530: "Your payments" -- the signed-in person's own payments (PaymentHistoryController@index), newest first.
import { Head } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import PaymentHistoryList from '@/Components/PaymentHistoryList.vue'
import { t } from '@/Support/i18n'

defineProps({
    payments: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    statuses: { type: Array, default: () => [] },
})
</script>

<template>
    <Head :title="t('payments.page.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('payments.page.title') }}</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto w-full max-w-4xl px-4 space-y-4">
                <Card class="text-sm text-gray-700">
                    <p>{{ t('payments.page.intro') }}</p>
                </Card>

                <PaymentHistoryList
                    :payments="payments"
                    :filters="filters"
                    :statuses="statuses"
                    :url="route('payments')"
                    mode="own"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>

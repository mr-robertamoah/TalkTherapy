<script setup>
// SCRUM-524: the guardian hub -- one page for a guardian's tasks: the requests waiting on their answer as a guardian
// (GuardianHubController; answered here like on the counsellor dashboard), their wards' therapies and groups
// (WardTherapiesSection), and their guardianships with each ward's payments link (GuardianshipSection, the same card
// as on the profile page). Everything comes from what a guardian could already see; nothing new is shown.
// SCRUM-622 (SCRUM-593 M4): and a "Pay for <ward>" section per minor ward (WardPayablesSection) -- the checkout brings
// the guardian back here, and how the payment went is shown once (usePayment's status, as on a therapy's page).
import { ref, watchEffect } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import PageSection from '@/Components/PageSection.vue'
import RequestBadge from '@/Components/RequestBadge.vue'
import GuardianshipSection from '@/Components/GuardianshipSection.vue'
import WardTherapiesSection from '@/Components/WardTherapiesSection.vue'
import WardPayablesSection from '@/Components/WardPayablesSection.vue'
import usePayment from '@/Composables/usePayment'
import Alert from '@/Components/Alert.vue'
import useAlert from '@/Composables/useAlert'
import { t } from '@/Support/i18n'

defineProps({
    approvals: { type: Object, required: true },
    // SCRUM-622: [{ id, firstName }] -- the minor wards this guardian may pay for.
    payingWards: { type: Array, default: () => [] },
})

const { alertData, clearAlertData, setAlertData } = useAlert()
const { transactionStatus, statusBannerType, statusBannerMessage, dismissStatus } = usePayment(ref(null))

// Back from a checkout started here: how it went, once (transactionStatus is a flash value).
watchEffect(() => {
    if (!transactionStatus.value) return
    setAlertData({ type: statusBannerType.value, message: statusBannerMessage.value, time: 8000 })
    dismissStatus()
})

// An answered request reloads the list (and its count).
function answered() {
    router.reload({ only: ['approvals'], preserveScroll: true })
}
</script>

<template>
    <Head :title="t('guardian.hub.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('guardian.hub.title') }}</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto w-full max-w-5xl px-4 space-y-6">
                <p class="text-sm text-gray-700">{{ t('guardian.hub.intro') }}</p>

                <PageSection :level="3" :title="t('guardian.approvals.title')">
                    <p v-if="!approvals.total" class="text-sm text-gray-600">{{ t('guardian.approvals.empty') }}</p>
                    <div v-else class="space-y-3">
                        <RequestBadge
                            v-for="request in approvals.items"
                            :key="request.id"
                            :request="request"
                            class="!max-w-none"
                            @on-data="answered"
                            @refused="answered"
                            @alert="(data) => setAlertData(data)"
                        />
                        <p v-if="approvals.total > approvals.items.length" class="text-sm text-gray-600">
                            {{ t('guardian.approvals.more', { count: approvals.total - approvals.items.length }) }}
                        </p>
                    </div>
                </PageSection>

                <PageSection
                    v-for="ward in payingWards"
                    :key="ward.id"
                    :id="`pay-for-${ward.id}`"
                    :level="3"
                    :title="t('guardian.pay.title', { name: ward.firstName })"
                >
                    <WardPayablesSection :ward="ward" />
                </PageSection>

                <PageSection :level="3" :title="t('guardian.therapies.title')">
                    <WardTherapiesSection />
                </PageSection>

                <!-- Brings its own heading (the same card as on the profile page). -->
                <Card id="guardianship">
                    <GuardianshipSection class="max-w-xl" />
                </Card>
            </div>
        </div>

        <Alert
            :show="alertData.show"
            :type="alertData.type"
            :message="alertData.message"
            :time="alertData.time"
            @close="clearAlertData"
        />
    </AuthenticatedLayout>
</template>

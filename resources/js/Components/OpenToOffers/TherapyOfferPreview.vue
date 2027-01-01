<script setup>
// SCRUM-501 (TT-4.43c): a private therapy open to offers, as a counsellor who may offer on it sees it on its page
// (EnsureUserHasAccessToTherapyAction::PREVIEW_OFFER). Only what TherapyOfferPreviewResource sends -- never the client --
// and one action, "Offer to help", where the server decided it (viewer.action). No participant actions.
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import PreferenceMatchMark from '@/Components/PreferenceMatchMark.vue'
import OfferToHelpConfirm from '@/Components/OpenToOffers/OfferToHelpConfirm.vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'
import { paymentLines } from '@/Support/openToOffers'
import Card from '@/Components/Card.vue'

const props = defineProps({
    therapy: { type: Object, required: true },
})

const { formatDate, formatMoneyMajor } = useFormat()

const action = ref(props.therapy.viewer?.action ?? 'view')
const confirming = ref(false)
const sent = ref(false)
watch(() => props.therapy.viewer?.action, (value) => { if (value) action.value = value })

const cases = computed(() => (props.therapy.cases ?? []).map((item) => item.name).join(', '))

function paymentText(line) {
    switch (line.kind) {
        case 'free': return t('offers.preview.free')
        case 'perTherapy': return t('offers.preview.paid_per_therapy', { price: formatMoneyMajor(line.amount, line.currency) })
        case 'perSession': return t('offers.preview.paid_per_session', { price: formatMoneyMajor(line.amount, line.currency) })
        case 'inPerson': return t('offers.preview.paid_in_person', { price: formatMoneyMajor(line.amount, line.currency) })
        default: return t('offers.preview.paid')
    }
}

const payment = computed(() => paymentLines(props.therapy).map(paymentText))

const sessionType = computed(() => {
    if (props.therapy.sessionType?.toUpperCase() === 'ONCE') return t('offers.preview.once')
    if (props.therapy.sessionType?.toUpperCase() === 'PERIODIC') return t('offers.preview.periodic')

    // Review nit 8: never the raw stored value.
    return t('offers.preview.none')
})

function offerSent() {
    confirming.value = false
    sent.value = true
    action.value = 'offerSent'
    router.reload({ only: ['therapy'] })
}
</script>

<template>
    <Card as="section" aria-labelledby="offer-preview-title">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 id="offer-preview-title" class="text-lg font-medium text-gray-900">{{ t('offers.preview.title') }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ t('offers.preview.intro') }}</p>
            </div>
            <PreferenceMatchMark v-if="therapy.viewer?.matchesPreferences" />
        </div>

        <dl class="mt-5 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
            <div>
                <dt class="font-medium text-gray-700">{{ t('offers.preview.cases') }}</dt>
                <dd class="mt-0.5 text-gray-900">{{ cases || t('offers.preview.none') }}</dd>
            </div>
            <div>
                <dt class="font-medium text-gray-700">{{ t('offers.preview.session_type') }}</dt>
                <dd class="mt-0.5 text-gray-900">{{ sessionType }}</dd>
            </div>
            <div>
                <dt class="font-medium text-gray-700">{{ t('offers.preview.payment') }}</dt>
                <dd v-for="(line, index) in payment" :key="index" class="mt-0.5 text-gray-900">{{ line }}</dd>
            </div>
            <div>
                <dt class="font-medium text-gray-700">{{ t('offers.preview.in_person') }}</dt>
                <dd class="mt-0.5 text-gray-900">{{ therapy.allowInPerson ? t('offers.preview.yes') : t('offers.preview.no') }}</dd>
            </div>
            <div>
                <dt class="font-medium text-gray-700">{{ t('offers.preview.created') }}</dt>
                <dd class="mt-0.5 text-gray-900">{{ formatDate(therapy.createdAt, { year: 'numeric', month: 'long', day: 'numeric' }) }}</dd>
            </div>
        </dl>

        <div class="mt-5">
            <h3 class="text-sm font-medium text-gray-700">{{ t('offers.preview.story') }}</h3>
            <p v-if="therapy.storyShown && therapy.backgroundStory" class="mt-1 whitespace-pre-line text-sm text-gray-900">{{ therapy.backgroundStory }}</p>
            <p v-else class="mt-1 text-sm text-gray-600">{{ t('offers.story_hidden') }}</p>
        </div>

        <div class="mt-6 border-t border-gray-100 pt-4">
            <PrimaryButton v-if="action === 'offer'" type="button" @click="confirming = true">{{ t('offers.preview.offer') }}</PrimaryButton>
            <p v-else-if="action === 'offerSent'" class="text-sm text-gray-800" role="status">{{ sent ? t('offers.preview.sent') : t('offers.preview.offer_sent') }}</p>
            <p v-else class="text-sm text-gray-600">{{ t('offers.preview.cannot_offer') }}</p>
        </div>

        <OfferToHelpConfirm :show="confirming" :therapy-id="therapy.id" @close="confirming = false" @sent="offerSent" />
    </Card>
</template>

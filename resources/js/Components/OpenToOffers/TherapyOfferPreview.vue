<script setup>
// SCRUM-501 (TT-4.43c): a private therapy open to offers, as a counsellor who may offer on it sees it on its page
// (EnsureUserHasAccessToTherapyAction::PREVIEW_OFFER). Only what TherapyOfferPreviewResource sends -- never the client --
// and one action, "Offer to help", where the server decided it (viewer.action). No participant actions.
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import MiniModal from '@/Components/MiniModal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import PreferenceMatchMark from '@/Components/PreferenceMatchMark.vue'
import useFormat from '@/Composables/useFormat'
import { offerToHelp, refusalMessage } from '@/Composables/useOfferToHelp'
import { t } from '@/Support/i18n'
import { paymentLines } from '@/Support/openToOffers'

const props = defineProps({
    therapy: { type: Object, required: true },
})

const { formatDate } = useFormat()

const action = ref(props.therapy.viewer?.action ?? 'view')
const confirming = ref(false)
const sending = ref(false)
const error = ref('')
const sent = ref(false)
watch(() => props.therapy.viewer?.action, (value) => { if (value) action.value = value })

const cases = computed(() => (props.therapy.cases ?? []).map((item) => item.name).join(', '))

function paymentText(line) {
    switch (line.kind) {
        case 'free': return t('offers.preview.free')
        case 'perTherapy': return t('offers.preview.paid_per_therapy', { amount: line.amount, currency: line.currency })
        case 'perSession': return t('offers.preview.paid_per_session', { amount: line.amount, currency: line.currency })
        case 'inPerson': return t('offers.preview.paid_in_person', { amount: line.amount, currency: line.currency })
        default: return t('offers.preview.paid')
    }
}

const payment = computed(() => paymentLines(props.therapy).map(paymentText))

const sessionType = computed(() => {
    if (props.therapy.sessionType?.toUpperCase() === 'ONCE') return t('offers.preview.once')
    if (props.therapy.sessionType?.toUpperCase() === 'PERIODIC') return t('offers.preview.periodic')

    return props.therapy.sessionType ?? ''
})

async function sendOffer() {
    sending.value = true
    error.value = ''
    await offerToHelp('individual', props.therapy.id)
        .then(() => {
            confirming.value = false
            sent.value = true
            action.value = 'offerSent'
            router.reload({ only: ['therapy'] })
        })
        .catch((err) => { error.value = refusalMessage(err) })
        .finally(() => { sending.value = false })
}
</script>

<template>
    <section aria-labelledby="offer-preview-title" class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 id="offer-preview-title" class="text-lg font-semibold text-gray-900">{{ t('offers.preview.title') }}</h2>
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
            <p v-else class="mt-1 text-sm text-gray-600">{{ t('offers.preview.story_hidden') }}</p>
        </div>

        <div class="mt-6 border-t border-gray-100 pt-4">
            <PrimaryButton v-if="action === 'offer'" type="button" @click="() => { error = ''; confirming = true }">{{ t('offers.preview.offer') }}</PrimaryButton>
            <p v-else-if="action === 'offerSent'" class="text-sm text-gray-800" role="status">{{ sent ? t('offers.preview.sent') : t('offers.preview.offer_sent') }}</p>
            <p v-else-if="action === 'invited'" class="text-sm text-gray-800">{{ t('offers.preview.invited') }}</p>
            <p v-else class="text-sm text-gray-600">{{ t('offers.preview.cannot_offer') }}</p>
        </div>

        <MiniModal :show="confirming" labelledby="offer-preview-confirm-title" @close="confirming = false">
            <div class="p-1 text-left">
                <h2 id="offer-preview-confirm-title" class="text-base font-semibold text-gray-900">{{ t('offers.preview.offer_title') }}</h2>
                <p class="mt-2 text-sm text-gray-600">{{ t('offers.preview.offer_body') }}</p>
                <p v-if="error" class="mt-3 text-sm text-red-700" role="alert">{{ error }}</p>
                <div class="mt-5 flex justify-end gap-2">
                    <SecondaryButton type="button" :disabled="sending" @click="confirming = false">{{ t('offers.preview.cancel') }}</SecondaryButton>
                    <PrimaryButton type="button" :disabled="sending" @click="sendOffer">{{ sending ? t('offers.preview.sending') : t('offers.preview.send') }}</PrimaryButton>
                </div>
            </div>
        </MiniModal>
    </section>
</template>

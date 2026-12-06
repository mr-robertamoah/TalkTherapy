<script setup>
// SCRUM-501 (review fix 6): the one "Offer to help" confirmation for a private therapy open to offers -- used by the
// preview on its page and by the cards on the counsellor's list. Sends the offer (useOfferToHelp, the cards' request)
// and shows the server's refusal in place.
import { ref, watch } from 'vue'
import MiniModal from '@/Components/MiniModal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { offerToHelp, refusalMessage } from '@/Composables/useOfferToHelp'
import { t } from '@/Support/i18n'

const props = defineProps({
    show: { type: Boolean, default: false },
    therapyId: { type: Number, required: true },
})

const emit = defineEmits(['close', 'sent'])

const sending = ref(false)
const error = ref('')
watch(() => props.show, () => { error.value = '' })

async function send() {
    sending.value = true
    error.value = ''
    await offerToHelp('individual', props.therapyId)
        .then(() => emit('sent'))
        .catch((err) => { error.value = refusalMessage(err) })
        .finally(() => { sending.value = false })
}
</script>

<template>
    <MiniModal :show="show" :labelledby="`offer-confirm-title-${therapyId}`" @close="emit('close')">
        <div class="p-1 text-left">
            <h2 :id="`offer-confirm-title-${therapyId}`" class="text-base font-semibold text-gray-900">{{ t('offers.preview.offer_title') }}</h2>
            <p class="mt-2 text-sm text-gray-600">{{ t('offers.preview.offer_body') }}</p>
            <p v-if="error" class="mt-3 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-5 flex justify-end gap-2">
                <SecondaryButton type="button" :disabled="sending" @click="emit('close')">{{ t('offers.preview.cancel') }}</SecondaryButton>
                <PrimaryButton type="button" :disabled="sending" @click="send">{{ sending ? t('offers.preview.sending') : t('offers.preview.send') }}</PrimaryButton>
            </div>
        </div>
    </MiniModal>
</template>

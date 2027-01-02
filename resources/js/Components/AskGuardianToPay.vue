<script setup>
// SCRUM-624 (SCRUM-593 M6): beside a minor's own pay button -- "Ask a guardian to pay" tells their guardians who could pay
// for this place (AskGuardiansToPayAction; once a day per place), with a link to their Guardian Hub's pay card. Shown only
// when the server says they have a guardian to ask (`state`: GetGuardianPaymentAskStateAction), and reads "Asked your
// guardian" for a day after, across reloads. When a guardian pays, the ward is told as for any guardian's payment.
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { askRouteFor, canAskGuardian, markAsked, wasAsked } from '@/Support/guardianPayAsk.js'
import { t } from '@/Support/i18n'

const props = defineProps({
    // 'therapy' | 'group_therapy' | 'session'
    subject: { type: String, required: true },
    id: { default: null },
    // The page's guardianPayAsk (or the home page's paymentRequiredGuardianAsk) prop.
    state: { type: Object, default: null },
    // The place's payments are simulated (the ward's own button reads "Continue" and opens it for free): not shown --
    // there is nothing for a guardian to pay (the server refuses it too).
    simulated: { type: Boolean, default: false },
    // Centred under a centred pay button (the session dialog, the home page's banner).
    centered: { type: Boolean, default: false },
})

const shown = computed(() => !props.simulated && canAskGuardian(props.state, props.subject, props.id))
const asked = ref(wasAsked(props.state, props.subject, props.id))
const asking = ref(false)
const note = ref('')
const error = ref('')

// Another session in the same dialog, or fresh props after a reload.
watch(() => [props.state, props.subject, props.id], () => {
    asked.value = wasAsked(props.state, props.subject, props.id)
    note.value = ''
    error.value = ''
})

async function ask() {
    if (asking.value || asked.value) return

    asking.value = true
    error.value = ''
    try {
        const { data } = await axios.post(route(askRouteFor(props.subject), props.id))
        asked.value = true
        // The page's prop too, so switching to another session and back (the same dialog) still reads "asked".
        markAsked(props.state, props.subject, props.id)
        note.value = data?.message || t('guardian.pay.ask.sent')
    } catch (err) {
        error.value = err.response?.data?.message || t('guardian.pay.ask.failed')
    } finally {
        asking.value = false
    }
}
</script>

<template>
    <div v-if="shown" class="flex flex-col gap-1" :class="centered ? 'items-center text-center' : 'items-start'">
        <SecondaryButton :disabled="asked" :busy="asking" @click="ask">
            {{ asked ? t('guardian.pay.ask.asked') : (asking ? t('guardian.pay.ask.asking') : t('guardian.pay.ask.button')) }}
        </SecondaryButton>
        <p v-if="note" class="max-w-xs text-sm text-gray-700" role="status">{{ note }}</p>
        <p v-if="error" class="max-w-xs text-sm text-red-700" role="alert">{{ error }}</p>
    </div>
</template>

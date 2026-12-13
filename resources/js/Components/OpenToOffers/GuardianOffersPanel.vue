<script setup>
// SCRUM-501 (TT-4.43c): a minor client's active guardian, on the therapy's page (TherapyResource sends offersViewer
// 'guardian' only to them). They see the current settings, turn offers (or only the story) off -- which also blocks the
// young person turning either back on, or making the therapy public (D6/D7) -- and lift that block. They can never turn
// anything on. The server decides (TherapyController::closeToOffersAsGuardian / allowOffersAsGuardian).
//
// Local state, updated from each answer, as VideoConsentPanel does: the page keeps its own copy of the therapy.
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { refusalMessage } from '@/Composables/useOfferToHelp'
import { t } from '@/Support/i18n'

const props = defineProps({
    therapy: { type: Object, required: true },
})

const open = ref(!!props.therapy.openToOffers)
const story = ref(!!props.therapy.offersShowStory)
const blocked = ref(!!props.therapy.offersClosedByGuardian)
watch(() => props.therapy, (therapy) => {
    open.value = !!therapy.openToOffers
    story.value = !!therapy.offersShowStory
    blocked.value = !!therapy.offersClosedByGuardian
})

const saving = ref(false)
const message = ref({ text: '', failed: false })

// A public therapy takes offers too, until the guardian turns them off (D7).
const takesOffers = computed(() => !blocked.value && (open.value || !!props.therapy.public))

async function save(request, done, text) {
    saving.value = true
    message.value = { text: '', failed: false }
    await request()
        .then(() => {
            done()
            message.value = { text, failed: false }
            router.reload({ only: ['therapy'] })
        })
        .catch((err) => { message.value = { text: refusalMessage(err, t('offers.guardian.failed')), failed: true } })
        .finally(() => { saving.value = false })
}

function turnOff() {
    const body = story.value ? { openToOffers: false, offersShowStory: false } : { openToOffers: false }
    save(
        () => axios.patch(route('therapies.open_to_offers.close', { therapyId: props.therapy.id }), body),
        () => { open.value = false; story.value = false; blocked.value = true },
        t('offers.guardian.turned_off'),
    )
}

function hideStory() {
    save(
        () => axios.patch(route('therapies.open_to_offers.close', { therapyId: props.therapy.id }), { offersShowStory: false }),
        () => { story.value = false; blocked.value = true },
        t('offers.guardian.story_hidden'),
    )
}

function allow() {
    save(
        () => axios.delete(route('therapies.open_to_offers.allow', { therapyId: props.therapy.id })),
        () => { blocked.value = false },
        t('offers.guardian.allowed'),
    )
}
</script>

<template>
    <section aria-labelledby="guardian-offers-title" class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6 shadow-sm">
        <h2 id="guardian-offers-title" class="text-lg font-medium text-gray-900">{{ t('offers.guardian.title') }}</h2>
        <p class="mt-1 text-sm text-gray-600">{{ t('offers.guardian.intro') }}</p>

        <ul class="mt-4 space-y-1 text-sm text-gray-800">
            <li v-if="therapy.public && !blocked">{{ t('offers.guardian.public') }}</li>
            <li>{{ open ? t('offers.guardian.open_on') : t('offers.guardian.open_off') }}</li>
            <li>{{ story ? t('offers.guardian.story_on') : t('offers.guardian.story_off') }}</li>
        </ul>

        <p v-if="blocked" class="mt-4 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-800">{{ t('offers.guardian.blocked') }}</p>

        <div class="mt-4 flex flex-wrap gap-2">
            <PrimaryButton v-if="takesOffers" type="button" :disabled="saving" @click="turnOff">{{ t('offers.guardian.turn_off') }}</PrimaryButton>
            <SecondaryButton v-if="story" type="button" :disabled="saving" @click="hideStory">{{ t('offers.guardian.hide_story') }}</SecondaryButton>
            <SecondaryButton v-if="blocked" type="button" :disabled="saving" @click="allow">{{ t('offers.guardian.allow') }}</SecondaryButton>
        </div>
        <p v-if="blocked" class="mt-2 text-xs text-gray-600">{{ t('offers.guardian.allow_hint') }}</p>
        <p v-if="saving" class="mt-2 text-xs text-gray-600" role="status">{{ t('offers.guardian.saving') }}</p>
        <p v-if="message.text" class="mt-2 text-sm" :class="message.failed ? 'text-red-700' : 'text-green-800'" :role="message.failed ? 'alert' : 'status'">{{ message.text }}</p>
    </section>
</template>

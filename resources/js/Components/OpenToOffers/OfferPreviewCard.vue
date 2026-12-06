<script setup>
// SCRUM-501 (TT-4.43c): one private therapy open to offers on the counsellor's list -- the shared card frame with only
// what TherapyOfferPreviewResource sends (never the client) and the preferences mark. Review fix 1: "View details"
// opens the preview on the therapy's page whatever the card's state, so a counsellor can read it before offering.
// The offer itself goes through OfferToHelpConfirm (review fix 6; TherapyCardAction's English confirm isn't used here).
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import TherapyCardFrame from '@/Components/TherapyCardFrame.vue'
import OfferToHelpConfirm from '@/Components/OpenToOffers/OfferToHelpConfirm.vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    therapy: { type: Object, required: true },
})

const action = ref(props.therapy.viewer?.action ?? 'view')
const confirming = ref(false)

const facts = computed(() => [
    t('offers.list.private'),
    (props.therapy.cases ?? []).map((item) => item.name).join(', ') || t('offers.list.no_cases'),
])

function sent() {
    confirming.value = false
    action.value = 'offerSent'
}
</script>

<template>
    <TherapyCardFrame
        kind="individual"
        :name="therapy.name"
        :description="therapy.storyShown ? therapy.backgroundStory : t('offers.story_hidden')"
        :facts="facts"
        :matches-preferences="!!therapy.viewer?.matchesPreferences"
    >
        <div class="flex flex-col items-center gap-2 text-center">
            <button
                v-if="action === 'offer'"
                type="button"
                class="inline-flex min-h-[40px] items-center justify-center rounded-lg bg-blue-600 px-4 text-sm font-medium text-white transition-colors hover:bg-blue-700"
                @click="confirming = true"
            >{{ t('offers.preview.offer') }}</button>
            <span
                v-else-if="action === 'offerSent'"
                class="inline-flex min-h-[32px] items-center rounded-full border border-gray-300 bg-white px-3 text-xs font-medium text-gray-700"
            >{{ t('offers.list.offer_sent') }}</span>
            <Link :href="route('therapies.get', { therapyId: therapy.id })" class="text-sm font-medium text-blue-700 underline">{{ t('offers.list.view_details') }}</Link>
        </div>

        <OfferToHelpConfirm :show="confirming" :therapy-id="therapy.id" @close="confirming = false" @sent="sent" />
    </TherapyCardFrame>
</template>

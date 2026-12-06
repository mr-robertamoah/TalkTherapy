<script setup>
// SCRUM-501 (TT-4.43c): one private therapy open to offers on the counsellor's list -- the shared card frame with only
// what TherapyOfferPreviewResource sends (never the client), the preferences mark, and the card's button from the
// server (viewer.action: "Offer to help", "Offer sent", or "View", which opens the preview).
import { computed } from 'vue'
import TherapyCardAction from '@/Components/TherapyCardAction.vue'
import TherapyCardFrame from '@/Components/TherapyCardFrame.vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    therapy: { type: Object, required: true },
})

const facts = computed(() => [
    t('offers.list.private'),
    (props.therapy.cases ?? []).map((item) => item.name).join(', ') || t('offers.list.no_cases'),
])
</script>

<template>
    <TherapyCardFrame
        kind="individual"
        :name="therapy.name"
        :description="therapy.storyShown ? therapy.backgroundStory : t('offers.list.story_hidden')"
        :facts="facts"
        :matches-preferences="!!therapy.viewer?.matchesPreferences"
    >
        <TherapyCardAction :item="therapy" kind="individual" />
    </TherapyCardFrame>
</template>

<script setup>
// SCRUM-501 (TT-4.43c): the client's "Open to offers" switches, in the create and edit forms of a private individual
// therapy waiting for a counsellor (the form decides when to show this -- offerSwitchesApply()). Says exactly what
// counsellors see, that the name is shown, and, for a minor, that the guardian is told. While the guardian's block is
// on (D6/D7) nothing can be turned on; the server refuses anyway (EnsureCanOpenTherapyToOffersAction).
import { computed } from 'vue'
import Checkbox from '@/Components/Checkbox.vue'
import InputError from '@/Components/InputError.vue'
import { t } from '@/Support/i18n'
import { switchStates } from '@/Support/openToOffers'

const props = defineProps({
    open: { type: Boolean, default: false },
    story: { type: Boolean, default: false },
    blocked: { type: Boolean, default: false },
    minor: { type: Boolean, default: false },
    openError: { type: String, default: '' },
    storyError: { type: String, default: '' },
})

const emit = defineEmits(['update:open', 'update:story'])

// Review nit 12: each switch is described by its hints (ids unique per form instance).
const uid = Math.random().toString(36).slice(2, 8)
const openHints = `offers-open-hints-${uid}`
const storyHints = `offers-story-hints-${uid}`

const states = computed(() => switchStates({ open: props.open, story: props.story, blocked: props.blocked }))

// Closing the therapy to offers takes the story with it, so it isn't left on for the next time.
function setOpen(value) {
    emit('update:open', value)
    if (!value && props.story) emit('update:story', false)
}
</script>

<template>
    <fieldset class="rounded-lg border border-gray-200 bg-white p-4">
        <legend class="px-1 text-sm font-semibold text-gray-800">{{ t('offers.form.title') }}</legend>

        <p v-if="blocked" class="mb-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
            {{ t('offers.form.blocked') }}
        </p>

        <label class="flex items-start gap-2">
            <Checkbox class="mt-0.5" :checked="open" :disabled="states.openDisabled" :aria-describedby="openHints" @update:checked="setOpen" />
            <span class="text-sm" :class="states.openDisabled ? 'text-gray-400' : 'text-gray-800'">{{ t('offers.form.open') }}</span>
        </label>
        <div :id="openHints">
            <p class="mt-1 text-xs text-gray-600">{{ t('offers.form.open_hint') }}</p>
            <p class="mt-1 text-xs text-gray-600">{{ t('offers.form.what_they_see') }}</p>
            <p class="mt-1 text-xs font-medium text-gray-700">{{ t('offers.form.name_warning') }}</p>
            <p v-if="minor" class="mt-1 text-xs text-gray-700">{{ t('offers.form.guardian_told') }}</p>
        </div>
        <InputError class="mt-2" :message="openError" />

        <label class="mt-4 flex items-start gap-2">
            <Checkbox class="mt-0.5" :checked="story" :disabled="states.storyDisabled" :aria-describedby="storyHints" @update:checked="(value) => emit('update:story', value)" />
            <span class="text-sm" :class="states.storyDisabled ? 'text-gray-400' : 'text-gray-800'">{{ t('offers.form.show_story') }}</span>
        </label>
        <div :id="storyHints">
            <p class="mt-1 text-xs text-gray-600">{{ t('offers.form.show_story_hint') }}</p>
            <p v-if="!open && !story && !blocked" class="mt-1 text-xs text-gray-500">{{ t('offers.form.show_story_needs_open') }}</p>
        </div>
        <InputError class="mt-2" :message="storyError" />
    </fieldset>
</template>

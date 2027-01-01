<script setup>
// SCRUM-595: a group member whose organisation would pay for their place (pay-per-use) chooses who pays -- their
// organisation (its card is charged the group's listed price at once) or themselves (their own checkout, as before).
// Shown instead of the plain pay button only when `payers` isn't empty (GroupTherapyResource's organizationPayers).
import { ref, watch } from 'vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import WarningButton from '@/Components/WarningButton.vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    // [{ id, name }] -- the viewer's own organisations that would pay.
    payers: { type: Array, required: true },
    busy: { type: Boolean, default: false },
    // Keeps the radios' ids unique when more than one choice is on a page.
    idPrefix: { type: String, default: 'org-pays' },
    // The pay button's own label and look, as the plain pay button would show them ("try payment again" after a failed
    // attempt, "Continue" while payments are simulated) -- the same button, with the choice above it.
    label: { type: String, default: null },
    retry: { type: Boolean, default: false },
})

const emit = defineEmits(['pay'])

// The first organisation by default; null = pay myself.
const choice = ref(props.payers[0]?.id ?? null)
watch(() => props.payers, (payers) => {
    if (choice.value !== null && !payers.some((payer) => payer.id === choice.value)) choice.value = payers[0]?.id ?? null
})
</script>

<template>
    <fieldset class="w-full">
        <legend class="text-sm font-medium text-gray-800">{{ t('payments.organisation_pays.question') }}</legend>
        <div class="mt-2 space-y-2 text-sm text-gray-700">
            <label
                v-for="payer in payers"
                :key="payer.id"
                :for="`${idPrefix}-${payer.id}`"
                class="flex items-start gap-2 rounded-md border border-gray-200 bg-white p-3"
            >
                <input :id="`${idPrefix}-${payer.id}`" v-model="choice" type="radio" :value="payer.id" class="mt-0.5" />
                <span class="min-w-0">
                    <span class="block break-words font-medium text-gray-900">{{ t('payments.organisation_pays.by_organisation', { organisation: payer.name }) }}</span>
                    <span class="mt-0.5 block text-xs text-gray-600">{{ t('payments.organisation_pays.by_organisation_help') }}</span>
                </span>
            </label>
            <label :for="`${idPrefix}-self`" class="flex items-start gap-2 rounded-md border border-gray-200 bg-white p-3">
                <input :id="`${idPrefix}-self`" v-model="choice" type="radio" :value="null" class="mt-0.5" />
                <span class="font-medium text-gray-900">{{ t('payments.organisation_pays.yourself') }}</span>
            </label>
        </div>
        <component
            :is="retry ? WarningButton : PrimaryButton"
            class="mt-3"
            :busy="busy"
            :disabled="busy"
            @click="emit('pay', choice)"
        >{{ label ?? t('payments.organisation_pays.continue') }}</component>
    </fieldset>
</template>

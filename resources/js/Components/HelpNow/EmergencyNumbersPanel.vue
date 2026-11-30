<script setup>
// SCRUM-33, extracted for SCRUM-32: the emergency number(s) for a country (verified numbers only; none
// means "contact your local emergency services", never a guess), with a country picker. Shared state
// with the "I need help now" dialog (useHelpNow), so it loads once -- in a counsellor's safety flag it
// starts on their own country, and changing it there changes the dialog's too (one list of numbers).
import { defineAsyncComponent, onMounted, ref, watch } from 'vue'
import useHelpNow from '@/Composables/useHelpNow'
import LocalizedText from '@/Components/LocalizedText.vue'
import { langFor, t } from '@/Support/i18n'
// Loaded only when "Change country" is used: the full list isn't sent to every page.
const CountrySelect = defineAsyncComponent(() => import('@/Components/CountrySelect.vue'))

const props = defineProps({
    // Not given: safety.numbers.heading.
    heading: { type: String, default: null },
    inputId: { type: String, default: 'emergency-numbers-country' },
    // Not given: safety.numbers.country_label.
    countryLabel: { type: String, default: null },
})

const { numbers, numbersLoading, numbersFailed, loadNumbers } = useHelpNow()
const changingCountry = ref(false)
const countryCode = ref('')

watch(countryCode, (code) => {
    if (!code) return
    changingCountry.value = false
    loadNumbers(code)
})

onMounted(() => {
    if (!numbers.value.country && !numbersLoading.value) loadNumbers()
})

</script>

<template>
    <section class="rounded-lg border border-red-200 bg-red-50 p-4" :aria-labelledby="`${props.inputId}-heading`">
        <h3 :id="`${props.inputId}-heading`" class="text-sm font-semibold text-red-900" :lang="heading ? undefined : langFor('safety.numbers.heading')">{{ heading ?? t('safety.numbers.heading') }}</h3>
        <LocalizedText v-if="numbersLoading" as="p" class="mt-2 text-sm text-red-900" k="safety.numbers.finding" />
        <template v-else-if="numbers.numbers?.length">
            <p class="mt-1 text-sm text-red-900"><LocalizedText v-if="numbers.country?.name" k="safety.numbers.call_now_in" :replacements="{ country: numbers.country.name }" /><LocalizedText v-else k="safety.numbers.call_now" /></p>
            <ul class="mt-2 space-y-2">
                <li v-for="number in numbers.numbers" :key="number.id">
                    <a :href="`tel:${number.number.replace(/[^0-9+]/g, '')}`" class="inline-flex min-h-[44px] items-center gap-2 rounded-md bg-red-700 px-4 text-base font-semibold text-white hover:bg-red-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-red-300">
                        {{ number.label }}: <span class="tabular-nums">{{ number.number }}</span>
                    </a>
                    <span v-if="number.notes" class="ml-2 text-xs text-red-900">{{ number.notes }}</span>
                </li>
            </ul>
            <LocalizedText as="p" class="mt-2 text-xs text-red-900" k="safety.numbers.checked" :replacements="{ date: numbers.numbers[0].verifiedAt }" />
        </template>
        <p v-else class="mt-2 text-sm text-red-900">
            <LocalizedText v-if="numbers.country?.name" k="safety.numbers.contact_local_in" :replacements="{ country: numbers.country.name }" />
            <LocalizedText v-else k="safety.numbers.contact_local" /> <LocalizedText v-if="numbersFailed" k="safety.numbers.load_failed" />
        </p>

        <div class="mt-3 text-sm">
            <button v-if="!changingCountry" type="button" class="font-medium text-red-900 underline" @click="changingCountry = true">
                <LocalizedText v-if="numbers.country?.name" k="safety.numbers.change_country_from" :replacements="{ country: numbers.country.name }" />
                <LocalizedText v-else k="safety.numbers.change_country" />
            </button>
            <div v-else>
                <label :for="props.inputId" class="block text-xs font-medium text-red-900" :lang="countryLabel ? undefined : langFor('safety.numbers.country_label')">{{ countryLabel ?? t('safety.numbers.country_label') }}</label>
                <CountrySelect v-model="countryCode" by="code" :input-id="props.inputId" :clearable="false" class="mt-1" />
            </div>
        </div>
    </section>
</template>

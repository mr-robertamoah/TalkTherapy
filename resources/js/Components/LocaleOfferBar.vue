<script setup>
// SCRUM-485 (TT-9.3g): the one-time offer to switch to the browser's language -- a slim bar in the page's flow, worded
// in that language by the server (`localeOffer`), so it carries that language's `lang`. When it shows:
// resources/js/Support/localeOffer.js. "Switch" saves the language (POST /locale, then a reload); "Keep English" only
// remembers that this device answered. Either way it's never asked again on this device.
import { computed, nextTick, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { switchLocale } from '@/Support/i18n'
import { answeredCookie, hasAnswered, shouldOfferLocale, unansweredCookie } from '@/Support/localeOffer'

const page = usePage()

const answered = ref(hasAnswered(typeof document === 'undefined' ? '' : document.cookie))
const switching = ref(false)
const failed = ref(false)

const offer = computed(() => page.props.localeOffer)

const show = computed(() => shouldOfferLocale({
    suggestedLocale: page.props.suggestedLocale,
    supportedLocales: page.props.supportedLocales,
    offer: offer.value,
    answered: answered.value,
    routeName: route().current(),
}))

function remember() {
    document.cookie = answeredCookie({ secure: window.location.protocol === 'https:' })
}

function keepEnglish() {
    remember()
    answered.value = true
    // The bar (and the button just pressed) is gone: keyboard focus goes to the page's main content, not <body>.
    nextTick(() => document.getElementById('main-content')?.focus())
}

async function switchToSuggested() {
    if (switching.value) return
    switching.value = true
    failed.value = false
    remember()

    if (!(await switchLocale(offer.value.locale))) {
        // Not saved: the question stays open on this device.
        document.cookie = unansweredCookie()
        failed.value = true
        switching.value = false
    }
}
</script>

<template>
    <aside
        v-if="show"
        :lang="offer.lang"
        :aria-label="offer.label"
        class="border-b border-gray-200 bg-white shadow-sm"
    >
        <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2 text-sm text-gray-800 sm:px-6 lg:px-8">
            <p class="w-full min-w-0 sm:w-auto sm:flex-1">
                {{ offer.question }}
                <span v-if="failed" role="alert" class="block font-medium text-red-700">{{ offer.failed }}</span>
            </p>
            <div class="flex shrink-0 items-center gap-3">
                <button
                    type="button"
                    :disabled="switching"
                    @click="switchToSuggested"
                    class="rounded-md bg-indigo-700 px-3 py-1.5 font-medium text-white hover:bg-indigo-800 focus:outline-none focus:ring-2 focus:ring-indigo-600 focus:ring-offset-2 disabled:opacity-60"
                >{{ offer.switch }}</button>
                <button
                    type="button"
                    :disabled="switching"
                    @click="keepEnglish"
                    class="rounded-md border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-800 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-600 focus:ring-offset-2 disabled:opacity-60"
                >{{ offer.keep }}</button>
            </div>
        </div>
    </aside>
</template>

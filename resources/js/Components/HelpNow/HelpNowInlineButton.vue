<script setup>
// SCRUM-516 (UI-7): "I need help now" as part of a page's own layout -- the chat pages put it at the start of their
// message bar, so it is always on screen there and never covers a message or the box. While one is mounted,
// HelpNowRoot hides its floating button (useHelpNow's inlineButtons); both open the same dialog.
// A round button on phones and tablets; from lg up, the full pill.
import { computed, onBeforeUnmount, onMounted } from 'vue'
import useHelpNow from '@/Composables/useHelpNow'
import LocalizedText from '@/Components/LocalizedText.vue'
import { langFor, t } from '@/Support/i18n'

const { inlineButtons, request, show } = useHelpNow()
const waiting = computed(() => request.value?.status === 'WAITING')

onMounted(() => { inlineButtons.value++ })
onBeforeUnmount(() => { inlineButtons.value = Math.max(0, inlineButtons.value - 1) })
</script>

<template>
    <button
        type="button"
        class="inline-flex h-11 w-11 shrink-0 items-center justify-center gap-2 rounded-full bg-red-700 text-sm font-semibold text-white shadow-sm hover:bg-red-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-red-300 lg:w-auto lg:px-4"
        :aria-label="waiting ? t('safety.help_now.button_waiting') : t('safety.help_now.button')"
        :lang="langFor('safety.help_now.button')"
        @click="show"
    >
        <svg class="h-5 w-5 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm0-4a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-5.66-1.17 2.12-2.12a3.97 3.97 0 0 1 0-1.42L4.34 7.17a6 6 0 0 0 0 5.66Zm11.32 0a6 6 0 0 0 0-5.66l-2.12 2.12c.1.47.1.95 0 1.42l2.12 2.12ZM7.17 4.34l2.12 2.12c.47-.1.95-.1 1.42 0l2.12-2.12a6 6 0 0 0-5.66 0Zm0 11.32a6 6 0 0 0 5.66 0l-2.12-2.12c-.47.1-.95.1-1.42 0l-2.12 2.12Z" clip-rule="evenodd" />
        </svg>
        <LocalizedText class="sr-only lg:not-sr-only lg:whitespace-nowrap" k="safety.help_now.button" />
        <span v-if="waiting" class="h-2 w-2 shrink-0 rounded-full bg-white" aria-hidden="true"></span>
    </button>
</template>

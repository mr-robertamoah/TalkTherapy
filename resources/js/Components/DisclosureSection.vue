<script setup>
// SCRUM-515: one collapsible section (an accessible disclosure: a heading whose button has aria-expanded and
// aria-controls). Its content is rendered only while it is open, so anything inside loads when the section is opened
// -- the same as the therapy page's old tabs, which rendered only the active one.
import { useId } from 'vue'

defineProps({
    title: {
        type: String,
        required: true,
    },
    // The heading level of the section's button (3 under a card's h2).
    level: {
        type: Number,
        default: 3,
        validator: (value) => value >= 2 && value <= 6,
    },
    // Make the panel a region landmark (named by its button). Off by default: a page of many sections shouldn't
    // flood the landmark list.
    region: {
        type: Boolean,
        default: false,
    },
})

const open = defineModel('open', { type: Boolean, default: false })

const id = useId()
</script>

<template>
    <div>
        <component :is="`h${level}`" class="text-base font-medium text-gray-900">
            <button
                :id="`${id}-button`"
                type="button"
                class="flex min-h-[44px] w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 sm:px-6"
                :aria-expanded="open ? 'true' : 'false'"
                :aria-controls="`${id}-panel`"
                @click="open = !open"
            >
                <span class="min-w-0 break-words">{{ title }}</span>
                <svg
                    class="h-5 w-5 shrink-0 text-gray-500 transition-transform"
                    :class="{ 'rotate-180': open }"
                    viewBox="0 0 20 20"
                    fill="currentColor"
                    aria-hidden="true"
                >
                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
                </svg>
            </button>
        </component>
        <!-- The panel's element stays (aria-controls points at it); its content is there only while open. -->
        <div
            :id="`${id}-panel`"
            :role="region ? 'region' : undefined"
            :aria-labelledby="region ? `${id}-button` : undefined"
            :hidden="!open"
            class="min-w-0 px-4 pb-4 sm:px-6"
        >
            <slot v-if="open" />
        </div>
    </div>
</template>

<script setup>
// SCRUM-511: the one card -- a white panel with a light border and a small shadow, sitting on the layout's page
// background. Pages use this (or PageSection) instead of hand-styling bg/shadow/rounded on each section.
defineProps({
    // The element to render, e.g. 'section' or 'li'.
    as: {
        type: String,
        default: 'div',
    },
    // Pad the content (p-4 on phones, p-6 from sm). Off for a card whose content brings its own padding.
    padded: {
        type: Boolean,
        default: true,
    },
})
</script>

<template>
    <component
        :is="as"
        class="bg-white rounded-lg border border-gray-200 shadow-sm"
        :class="{ 'p-4 sm:p-6': padded }"
    >
        <slot />
    </component>
</template>

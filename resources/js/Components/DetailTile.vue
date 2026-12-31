<script setup>
// SCRUM-606: one label and value in a therapy page's sub-sections (stats, details, payment). Compact on a phone -- two
// to a row in the parent's <dl class="grid grid-cols-2 ..."> -- and a step larger from sm, so every sub-section shares
// one type and spacing scale. The value is the default slot (a badge may sit under it).
defineProps({
    label: {
        type: String,
        required: true,
    },
})
</script>

<template>
    <div class="min-w-0 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 sm:px-4 sm:py-3">
        <dt class="text-xs font-medium text-gray-600 sm:text-sm">{{ label }}</dt>
        <dd class="mt-0.5 break-words text-sm font-semibold text-gray-900 sm:text-base">
            <slot />
        </dd>
    </div>
</template>

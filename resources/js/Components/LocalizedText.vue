<script setup>
// SCRUM-480 (TT-9.3b): one translated line, marked `lang="en"` when it fell back to English (the active locale has no
// line for it, or it's safety/legal text not yet reviewed in that language) -- so a screen reader reads it as English
// on a page in another language. `count` picks a plural form (tChoice).
import { computed } from 'vue'
import { langFor, t, tChoice } from '@/Support/i18n'

const props = defineProps({
    k: { type: String, required: true },
    replacements: { type: Object, default: () => ({}) },
    count: { type: Number, default: null },
    as: { type: String, default: 'span' },
})

const text = computed(() => props.count === null ? t(props.k, props.replacements) : tChoice(props.k, props.count, props.replacements))
</script>

<template>
    <component :is="as" :lang="langFor(k)">{{ text }}</component>
</template>

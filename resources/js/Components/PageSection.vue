<script setup>
// SCRUM-511: a titled page section -- a Card with the one section-title style, optional actions beside the title
// (wrapping under it on narrow screens), then the content. The heading names the section (aria-labelledby).
import { computed, useId, useSlots } from 'vue'
import Card from '@/Components/Card.vue'

const props = defineProps({
    // The heading text. Or use the #title slot.
    title: {
        type: String,
        default: '',
    },
    as: {
        type: String,
        default: 'section',
    },
})

const slots = useSlots()
const titleId = useId()
const hasTitle = computed(() => !!props.title || !!slots.title)
</script>

<template>
    <Card :as="as" :aria-labelledby="hasTitle ? titleId : undefined">
        <div v-if="hasTitle || $slots.actions" class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <h2 v-if="hasTitle" :id="titleId" class="text-lg font-medium text-gray-900">
                <slot name="title">{{ title }}</slot>
            </h2>
            <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2" :class="{ 'ms-auto': !hasTitle }">
                <slot name="actions" />
            </div>
        </div>
        <slot />
    </Card>
</template>

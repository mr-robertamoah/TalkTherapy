<script setup>
// SCRUM-511: a titled page section -- a Card with the one section-title style, optional actions beside the title
// (wrapping under it on narrow screens), then the content. As a landmark element (section/article/aside) the heading
// names it (aria-labelledby).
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
    // The heading level (h2 by default; 3 for sections under a page's own h2).
    level: {
        type: Number,
        default: 2,
        validator: (value) => value >= 2 && value <= 6,
    },
    // As Card's: off for content that brings its own padding.
    padded: {
        type: Boolean,
        default: true,
    },
})

const slots = useSlots()
const titleId = useId()
const hasTitle = computed(() => !!props.title || !!slots.title)
const labelled = computed(() => hasTitle.value && ['section', 'article', 'aside'].includes(props.as))
</script>

<template>
    <Card :as="as" :padded="padded" :aria-labelledby="labelled ? titleId : undefined">
        <div v-if="hasTitle || $slots.actions" class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <component :is="`h${level}`" v-if="hasTitle" :id="titleId" class="text-lg font-medium text-gray-900">
                <slot name="title">{{ title }}</slot>
            </component>
            <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2" :class="{ 'ms-auto': !hasTitle }">
                <slot name="actions" />
            </div>
        </div>
        <slot />
    </Card>
</template>

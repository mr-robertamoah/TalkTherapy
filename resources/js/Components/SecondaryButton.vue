<script setup>
// SCRUM-512: see BaseButton.vue -- props disabled, busy/processing, type (default "button": a secondary action never
// submits a form by accident); pass layout classes only, never colours.
import BaseButton from '@/Components/BaseButton.vue';

defineProps({
    type: {
        type: String,
        default: 'button',
    },
});
</script>

<template>
    <BaseButton variant="secondary" :type="type">
        <slot />
    </BaseButton>
</template>

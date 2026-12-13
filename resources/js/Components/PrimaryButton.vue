<script setup>
// SCRUM-512: see BaseButton.vue -- props disabled, busy/processing, type; pass layout classes only, never colours.
import BaseButton from '@/Components/BaseButton.vue';
</script>

<template>
    <BaseButton variant="primary">
        <slot />
    </BaseButton>
</template>

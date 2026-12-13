<script setup>
// SCRUM-512: a count on a nav item -- the number shown, and what it means read out instead (`label`).
defineProps({
    count: {
        type: String,
        required: true,
    },
    label: {
        type: String,
        required: true,
    },
});
</script>

<template>
    <span class="ms-2 inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-xs font-semibold leading-none text-white" aria-hidden="true">{{ count }}</span>
    <span class="sr-only">{{ label }}</span>
</template>

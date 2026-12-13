<template>
    <!-- SCRUM-134/145: a status line, never a click target. The full-width strip used to take clicks
         while shown, covering anything along the bottom of the screen (a modal's buttons).
         SCRUM-512: dark text on a pale fill (at least 4.5:1). -->
    <div class="fixed w-full z-10 left-0 bottom-4 pointer-events-none">
        <div
            v-bind="$attrs"
            class="rounded border my-2 transition duration-100 mx-auto text-center w-[80%] py-1 px-2 text-sm font-medium"
            :class="[show ? 'visible opacity-100 h-fit' : 'invisible opacity-0 h-0', danger ? 'text-red-900 bg-red-100 border-red-300' : 'text-green-900 bg-green-100 border-green-300']"
        >{{ text }}...</div>
    </div>
</template>

<script setup>
defineProps({
    text: {
        type: String,
        required: true,
    },
    show: {
        type: Boolean,
        required: true,
    },
    danger: {
        type: Boolean,
        default: false,
    },
})
</script>

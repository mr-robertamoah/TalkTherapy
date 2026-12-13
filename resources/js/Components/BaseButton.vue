<script setup>
// SCRUM-512: what every button variant shares -- a 44px tap target, a disabled look that needs no caller classes, and
// a busy state (`busy` or `processing`): disabled, aria-busy, with a spinner. Use the variants (PrimaryButton,
// SecondaryButton, DangerButton, WarningButton), not this; callers pass layout classes only, never colours.
import { computed } from 'vue';

const props = defineProps({
    variant: {
        type: String,
        default: 'primary',
    },
    // Unset: the browser's default (submit inside a form), as Primary/Danger always were.
    type: {
        type: String,
        default: undefined,
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    busy: {
        type: Boolean,
        default: false,
    },
    processing: {
        type: Boolean,
        default: false,
    },
});

const isBusy = computed(() => props.busy || props.processing);

// Each variant's own colours, and its "unavailable" look -- the latter only for a plain disabled button: a busy one is
// working, not unavailable, so it keeps its colours (review).
const VARIANTS = {
    primary: 'border-transparent bg-gray-800 text-white hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:ring-indigo-500',
    secondary: 'border-gray-300 bg-white text-gray-700 shadow-sm hover:bg-gray-50 focus:ring-indigo-500',
    danger: 'border-transparent bg-red-600 text-white hover:bg-red-500 active:bg-red-700 focus:ring-red-500',
    warning: 'border-transparent bg-amber-700 text-white hover:bg-amber-800 active:bg-amber-900 focus:ring-amber-500',
};

const DISABLED_LOOK = {
    primary: 'disabled:bg-gray-300 disabled:text-gray-600',
    secondary: 'disabled:bg-gray-100 disabled:text-gray-500',
    danger: 'disabled:bg-red-200 disabled:text-red-900',
    warning: 'disabled:bg-amber-200 disabled:text-amber-900',
};

const classes = computed(() => {
    const variant = VARIANTS[props.variant] ? props.variant : 'primary';

    return [
        VARIANTS[variant],
        isBusy.value ? 'cursor-wait' : `${DISABLED_LOOK[variant]} disabled:cursor-not-allowed disabled:shadow-none`,
    ];
});
</script>

<template>
    <button
        :type="type"
        :disabled="disabled || isBusy"
        :aria-busy="isBusy ? 'true' : undefined"
        class="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-md border px-4 py-2 text-xs font-semibold uppercase tracking-widest transition duration-150 ease-in-out focus:outline-none focus:ring-2 focus:ring-offset-2"
        :class="classes"
    >
        <svg
            v-if="isBusy"
            class="h-4 w-4 shrink-0 animate-spin"
            xmlns="http://www.w3.org/2000/svg"
            fill="none"
            viewBox="0 0 24 24"
            aria-hidden="true"
        >
            <circle class="opacity-30" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
        </svg>
        <slot />
    </button>
</template>

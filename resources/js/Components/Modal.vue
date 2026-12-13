<script setup>
// SCRUM-510: the one dialog. A titled header (h2 wired to aria-labelledby) with a close button, a body that is the
// only thing that scrolls, and an optional footer for Cancel/Submit. Phones: `sm` is a card, every other size fills
// the screen; header and footer stay put either way.
import { computed, onMounted, onUnmounted, ref, useId, useSlots, watch } from 'vue';
import useFocusTrap from '@/Composables/useFocusTrap';
import useScrollLock from '@/Composables/useScrollLock';
import { t } from '@/Support/i18n';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    // sm (confirmations) | md | lg | xl. Wins over maxWidth.
    size: {
        type: String,
        default: '',
    },
    // Legacy width (sm | md | lg | xl | 2xl), used when no size is given.
    maxWidth: {
        type: String,
        default: '2xl',
    },
    closeable: {
        type: Boolean,
        default: true,
    },
    // The visible heading, and the dialog's accessible name. Or use the #title slot.
    title: {
        type: String,
        default: '',
    },
    // Show the X in the header (only when closeable).
    closeButton: {
        type: Boolean,
        default: true,
    },
    // Pad the body (px-4 py-4 sm:px-6). Off by default: older callers pad their own content.
    padded: {
        type: Boolean,
        default: false,
    },
    // SCRUM-392: an accessible name without the header -- the id of a heading inside, or a label. Prefer title.
    labelledby: {
        type: String,
        default: '',
    },
    label: {
        type: String,
        default: '',
    },
    // Panel surface.
    classes: {
        type: String,
        default: 'shadow-xl bg-white',
    },
});

const emit = defineEmits(['close']);
const slots = useSlots();

// SCRUM-394: focus stays inside while it's open, and returns to the opener when it closes.
const dialog = ref(null);
const { isTop } = useFocusTrap(dialog, () => props.show);

useScrollLock(() => props.show);

const titleId = `modal-title-${useId()}`;
const hasHeader = computed(() => !!props.title || !!slots.title);

const close = () => {
    if (props.closeable) {
        emit('close');
    }
};

const closeOnEscape = (e) => {
    // Only the dialog on top closes (SCRUM-394 review: one Escape used to close every open dialog).
    if (e.key === 'Escape' && props.show && isTop()) {
        close();
    }
};

onMounted(() => document.addEventListener('keydown', closeOnEscape));

onUnmounted(() => {
    document.removeEventListener('keydown', closeOnEscape);
});

if (import.meta.env.DEV) {
    watch(() => props.show, (open) => {
        if (open && !hasHeader.value && !props.labelledby && !props.label) {
            console.warn('[Modal] A dialog opened with no accessible name -- pass a title (or labelledby/label).');
        }
    }, { immediate: true });
}

const LEGACY_SIZES = { sm: 'sm', md: 'sm', lg: 'md', xl: 'lg', '2xl': 'lg' };
const resolvedSize = computed(() => props.size || LEGACY_SIZES[props.maxWidth] || 'lg');

const widthClass = computed(() => ({
    sm: 'sm:max-w-md',
    md: 'sm:max-w-lg',
    lg: 'sm:max-w-2xl',
    xl: 'sm:max-w-4xl',
}[resolvedSize.value] ?? 'sm:max-w-2xl'));

const card = computed(() => resolvedSize.value === 'sm');
</script>

<template>
    <Teleport to="body">
        <Transition leave-active-class="duration-200">
            <div
                v-show="show"
                class="fixed inset-0 z-50 flex justify-center sm:items-center sm:p-6"
                :class="card ? 'items-center p-4' : 'items-stretch'"
            >
                <Transition
                    enter-active-class="ease-out duration-300"
                    enter-from-class="opacity-0"
                    enter-to-class="opacity-100"
                    leave-active-class="ease-in duration-200"
                    leave-from-class="opacity-100"
                    leave-to-class="opacity-0"
                >
                    <div v-show="show" class="fixed inset-0 transform transition-all" @click="close">
                        <div class="absolute inset-0 bg-gray-500 opacity-75" />
                    </div>
                </Transition>

                <Transition
                    enter-active-class="ease-out duration-300"
                    enter-from-class="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                    enter-to-class="opacity-100 translate-y-0 sm:scale-100"
                    leave-active-class="ease-in duration-200"
                    leave-from-class="opacity-100 translate-y-0 sm:scale-100"
                    leave-to-class="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                >
                    <div
                        v-show="show"
                        class="relative flex flex-col w-full min-w-0 overflow-hidden transform transition-all focus:outline-none sm:h-auto sm:max-h-[calc(100dvh-3rem)] sm:rounded-lg"
                        :class="[widthClass, classes, card ? 'max-h-full rounded-lg' : 'h-full']"
                        ref="dialog"
                        tabindex="-1"
                        role="dialog"
                        aria-modal="true"
                        :aria-labelledby="labelledby || (hasHeader ? titleId : undefined)"
                        :aria-label="labelledby || hasHeader ? undefined : (label || undefined)"
                    >
                        <template v-if="show">
                            <div
                                v-if="hasHeader"
                                class="shrink-0 flex items-start justify-between gap-3 border-b border-gray-200 bg-white px-4 py-2 sm:px-6"
                            >
                                <h2 :id="titleId" class="min-w-0 py-2 text-lg font-semibold text-gray-900 break-words">
                                    <slot name="title">{{ title }}</slot>
                                </h2>
                                <button
                                    v-if="closeable && closeButton"
                                    type="button"
                                    class="-me-2 inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    :aria-label="t('ui.close')"
                                    @click="close"
                                >
                                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>

                            <div
                                class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden overscroll-contain"
                                :class="{ 'px-4 py-4 sm:px-6': padded }"
                                scroll-region
                            >
                                <slot />
                            </div>

                            <div
                                v-if="$slots.footer"
                                class="shrink-0 flex flex-wrap items-center justify-end gap-2 border-t border-gray-200 bg-white px-4 py-3 sm:px-6"
                            >
                                <slot name="footer" />
                            </div>
                        </template>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>

<script>
// SCRUM-512 (review): every Alert on the page shares one stack, so errors left up until dismissed sit one under another
// instead of on top of each other. Made once, when this module first loads.
const STACK_ID = 'alert-stack'

if (typeof document !== 'undefined' && !document.getElementById(STACK_ID)) {
    const stack = document.createElement('div')
    stack.id = STACK_ID
    // SCRUM-201: it only positions the messages; clicks go through to the navbar under it.
    stack.className = 'fixed inset-x-0 top-0 mt-12 z-[1000] flex flex-col items-center p-4 pointer-events-none'
    document.body.appendChild(stack)
}
</script>

<script setup>
import { computed, onBeforeUnmount, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';
import useContactSupport from '@/Composables/useContactSupport';

const emits = defineEmits(['clicked', 'close'])

const props = defineProps({
    show: false,
    time: 3000,
    message: '',
    type: '',
    clickedData: {},
})

// SCRUM-512: an error is announced at once (role="alert") and stays until it's dismissed; anything else is a polite
// status that hides itself after `time`. Both live regions are always on the page (empty when nothing shows), so a
// screen reader notices the message arriving.
const isError = computed(() => ['failed', 'error'].includes(props.type))

// SCRUM-583: an error that asks the person to contact support (code contact_support -- Support/contactSupport.js) gets a
// link to the support form, saying which therapy or group page they were on.
const { forPage, isContactSupportMessage } = useContactSupport()
const supportHref = computed(() => (isError.value && isContactSupportMessage(props.message) ? forPage() : null))

let timer = null

function clearTimer() {
    clearTimeout(timer)
    timer = null
}

watch(
    () => [props.show, props.type, props.message],
    ([show]) => {
        clearTimer()
        if (show && !isError.value) {
            timer = setTimeout(() => emits('close'), props.time || 3000)
        }
    },
    { immediate: true }
)

onBeforeUnmount(clearTimer)

// SCRUM-386: `info` is a neutral notice (nothing succeeded or failed); anything else but `failed`
// keeps the success style. SCRUM-512: white text on each, at least 4.5:1.
const boxClasses = computed(() => (isError.value ? 'bg-red-700' : ({
    info: 'bg-gray-800',
}[props.type] ?? 'bg-green-700')))

const REGIONS = [
    { role: 'status', live: 'polite', error: false },
    { role: 'alert', live: 'assertive', error: true },
]

function clickedClose() {
    clearTimer()
    emits('close')
}
</script>

<template>
    <Teleport to="#alert-stack">
        <!-- Only the message box itself takes clicks. -->
        <div class="w-full flex flex-col items-center">
            <div
                v-for="region in REGIONS"
                :key="region.role"
                :role="region.role"
                :aria-live="region.live"
                aria-atomic="true"
                class="w-full flex justify-center"
            >
                <Transition
                    enter-active-class="transition duration-100 ease-out"
                    enter-from-class="opacity-0 translate-y-5"
                    leave-active-class="transition duration-100 ease-in"
                    leave-to-class="opacity-0 translate-y-5"
                >
                    <div
                        v-if="show && isError === region.error"
                        data-trap-include
                        class="mb-2 pointer-events-auto relative flex items-center w-full max-w-[calc(100vw-2rem)] sm:w-[80%] md:w-[60%] min-h-[50px] rounded-lg py-2 ps-4 pe-12 text-sm text-white shadow-lg"
                        :class="boxClasses"
                    >
                        <div class="flex-1 text-center break-words" @click.self="() => emits('clicked', clickedData)">
                            {{ message }}
                            <Link v-if="supportHref" :href="supportHref" class="ms-1 font-semibold underline rounded focus:outline-none focus:ring-2 focus:ring-white" @click="clickedClose">{{ t('layout.contact.support_link') }}</Link>
                        </div>
                        <button
                            type="button"
                            class="absolute top-1/2 end-1 -translate-y-1/2 inline-flex h-10 w-10 items-center justify-center rounded-md text-white hover:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-white"
                            :aria-label="t('ui.close')"
                            @click="clickedClose"
                        >
                            <span aria-hidden="true" class="text-base font-bold leading-none">{{ t('ui.close_mark') }}</span>
                        </button>
                    </div>
                </Transition>
            </div>
        </div>
    </Teleport>
</template>

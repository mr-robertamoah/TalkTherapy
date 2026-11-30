<script setup>
import { computed, watch } from 'vue';
import { t } from '@/Support/i18n';

const emits = defineEmits(['clicked', 'close'])

const props = defineProps({
    show: false,
    time: 3000,
    message: '',
    type: '',
    clickedData: {},
})

watch(
    () => props.show,
    () => {
        setTimeout(() => {
            emits('close')
        }, props.time)
    }
)

// SCRUM-386: `info` is a neutral notice (nothing succeeded or failed); anything else but `failed`
// keeps the success style.
const boxClasses = computed(() => ({
    failed: 'bg-red-600 text-red-200',
    info: 'bg-gray-800 text-white',
}[props.type] ?? 'bg-green-600 text-green-200'))

const closeClasses = computed(() => ({
    failed: 'bg-red-300 border-red-700 text-red-700',
    info: 'bg-white border-gray-700 text-gray-700',
}[props.type] ?? 'bg-green-300 border-green-700 text-green-700'))

function clickedClose() {
    emits('close')
}

</script>

<template>
    <Teleport to="body">
        <!-- SCRUM-201: the full-width wrapper only positions the message; it lets clicks through to
             the navbar under it. Only the message box itself takes clicks. -->
        <div
            class="transition duration-100 ease-in-out w-full mt-12 fixed top-0 z-[1000] flex justify-center items-center p-4 pointer-events-none"
            :class="[show ? 'opacity-100 translate-y-0 visible' : 'translate-y-5 opacity-25 invisible']"
        >
            <div
                class="flex justify-center relative items-center min-w-[300px] sm:w-[80%] md:w-[60%] mx-auto rounded-lg min-h-[50px] p-2 cursor-pointer"
                :class="[show ? 'pointer-events-auto' : 'pointer-events-none', boxClasses]"
            >
                <div 
                    @click.self="() => {
                        emits('clicked', clickedData)
                    }"
                >{{ message }}</div>
                <div 
                    @click="clickedClose"
                    class="absolute -top-2 -right-2 w-7 h-7 leading-none text-sm rounded-full p-2 cursor-pointer flex justify-center items-center border-2"
                    :class="closeClasses"
                >{{ t('ui.close_mark') }}</div>
            </div>
        </div>
    </Teleport>
</template>
<template>
    <!-- SCRUM-523: each step's explanation is always shown (it used to need a double-click, which phones and keyboards
    can't do), and the labels use text colours with AA contrast on white. -->
    <ol class="space-y-0">
        <li
            v-for="(step, idx) in computedSteps"
            :key="idx"
            class="flex gap-3"
            :aria-current="currentStep === idx + 1 ? 'step' : undefined"
        >
            <div class="flex flex-col items-center shrink-0" aria-hidden="true">
                <div
                    :class="[reached(idx) ? 'bg-green-700' : 'bg-gray-300']"
                    class="w-5 h-5 rounded-full flex justify-center items-center">
                    <div
                        :class="[reached(idx) ? 'bg-white' : 'bg-gray-500']"
                        class="w-2 h-2 rounded-full">
                    </div>
                </div>
                <div
                    v-if="computedSteps.length - 1 !== idx"
                    :class="[reached(idx + 1) ? 'bg-green-700' : 'bg-gray-300']"
                    class="w-0.5 grow min-h-4 my-1"
                ></div>
            </div>
            <div class="pb-3 min-w-0">
                <div
                    :class="[reached(idx) ? 'text-green-800' : 'text-gray-700']"
                    class="text-sm font-medium"
                >
                    {{ t('counsellors.steps.step', { name: step.name, number: idx + 1 }) }}
                    <span v-if="reached(idx)" class="sr-only">({{ t('counsellors.steps.reached') }})</span>
                </div>
                <p v-if="step.title" class="mt-0.5 text-xs text-pretty text-gray-600">{{ step.title }}</p>
            </div>
        </li>
    </ol>
</template>

<script setup>
import { computed } from "vue";
import { t } from '@/Support/i18n';

const props = defineProps({
    currentStep: {
        type: Number,
        required: true,
    },
    steps: {
        type: Array,
        default: () => [],
    },
})

const defaultSteps = computed(() => [
    {name: t('counsellors.steps.register'), title: t('counsellors.steps.register_title')},
    {name: t('counsellors.steps.verify'), title: t('counsellors.steps.verify_title')},
    {name: t('counsellors.steps.assist'), title: t('counsellors.steps.assist_title')},
    {name: t('counsellors.steps.talk'), title: t('counsellors.steps.talk_title')},
])

const computedSteps = computed(() => {
    return props.steps.length ? props.steps : defaultSteps.value
})

function reached(idx) {
    return props.currentStep >= idx + 1
}
</script>

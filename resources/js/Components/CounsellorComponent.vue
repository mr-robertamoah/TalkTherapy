<template>
    <div
        v-bind="$attrs"
        class="p-4 rounded-xl shadow-lg bg-white border border-gray-100 select-none cursor-pointer hover:shadow-xl transition-all duration-300"
        :class="forRequest ? 'w-64' : 'w-full max-w-[400px]'"
        @dblclick="() => {
            $emit('dblclick')
            if (useMinimal) return
            goToPage()
        }"
    >
        <div
            v-if="tag.length"
            class="bg-blue-600 text-blue-100 px-2 py-1 text-xs w-fit rounded ml-auto"
        >{{ tag }}</div>
        <div 
            v-if="counsellor.deleted" 
            class="p-2 text-red-700 text-center text-sm"
        >{{ t('counsellors.directory.deleted') }}</div>
        <div 
            v-else-if="useMinimal" 
            :class="[whiteText ? 'text-white' : 'text-gray-600']"
        >
            <!-- TODO: add section that allows viewing specialisation of counsellor -->
            <div class="flex items-center gap-2 mx-auto">
                <div class="capitalize text-sm align-middle">{{ counsellor.name }}</div>
                <div class="text-xs align-middle">{{ counsellor.username ? `@${counsellor.username}` : '' }}</div>
            </div>
            <slot></slot>
        </div>
        <div v-else>
            <div class="flex justify-start items-center cursor-pointer space-x-3 p-2 rounded-lg hover:bg-gray-50 transition-colors" :class="forRequest ? 'mb-2' : 'mb-4'">
                <Avatar class="shrink-0" :avatar-text="'...'" :size="forRequest ? 40 : 48" :src="counsellor?.avatar ?? ''"/>
                <div class="text-gray-700 flex min-w-0 flex-col space-y-1">
                    <div class="capitalize font-semibold text-base truncate">{{ counsellor.name }}</div>
                    <div class="text-sm text-gray-500">{{ counsellor.username ? `@${counsellor.username}` : '' }}</div>
                    <!-- SCRUM-30 -->
                    <CounsellorVerificationBadge v-if="counsellor.verification" class="w-fit" :verification="counsellor.verification" />
                </div>
            </div>
            <slot></slot>
            
            <div class="mt-3 flex justify-end items-center space-x-2" v-if="hasView && !counsellor.anonymous">
                <div
                    v-if="hasView && !counsellor.anonymous"
                    @click="() => view = true"
                    class="p-2 bg-gray-700 text-gray-200 cursor-pointer tracking-wide rounded min-w-[80px] text-center hover:bg-gray-600 hover:text-white transition duration-75">{{ t('counsellors.directory.view') }}</div>
            </div>
            <!-- SCRUM-393: in the "find a counsellor" picker, what they work with is a few lines of
                 small text (it used to be tabs of large chips, which made each card very tall). -->
            <div v-if="forRequest" class="text-xs text-gray-600">
                <dl class="space-y-1">
                    <div v-for="row in requestSummary" :key="row.label" class="flex gap-1">
                        <dt class="shrink-0 font-medium text-gray-700">{{ row.label }}:</dt>
                        <dd class="min-w-0 truncate" :class="{ capitalize: row.full }" :title="row.full">{{ row.text }}</dd>
                    </div>
                </dl>
                <button
                    type="button"
                    class="mt-3 inline-flex min-h-[36px] w-full items-center justify-center rounded-lg border border-blue-600 px-3 text-sm font-medium text-blue-700 hover:bg-blue-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                    @click.stop="$emit('select')"
                >{{ t('counsellors.directory.select') }}</button>
            </div>
            <div class="flex justify-end" v-if="online">
                <div 
                    class="mx-2 w-4 h-4 p-1 rounded-full flex justify-center items-center mr-2 bg-green-700"
                >
                    <div 
                        class="w-full h-full rounded-full bg-green-300"
                    ></div>
                </div>
            </div>
        </div>
    </div>

    <CounsellorModal
        :show="view"
        @close="() => view = false"
        :counsellor="counsellor"
    />
</template>

<script setup>
import { computed, ref } from 'vue';
import Avatar from './Avatar.vue';
import CounsellorVerificationBadge from './CounsellorVerificationBadge.vue';
import CounsellorModal from './CounsellorModal.vue';
import { router } from '@inertiajs/vue3';
import { t, tChoice } from '@/Support/i18n';

const props = defineProps({
    counsellor: {
        default: null
    },
    hasView: {
        type: Boolean,
        default: true
    },
    tag: {
        type: String,
        default: ''
    },
    useMinimal: {
        type: Boolean,
        default: false
    },
    whiteText: {
        type: Boolean,
        default: false
    },
    visitPage: {
        type: Boolean,
        default: true
    },
    online: {
        type: Boolean,
        default: false
    },
    forRequest: {
        type: Boolean,
        default: false
    },
})

const emits = defineEmits(['onResponse', 'dblclick', 'select'])


const view = ref(false)

// SCRUM-393: the picker's summary -- up to three names per kind, the rest counted. The names (cases, languages the
// counsellor speaks...) are the counsellor's own data, shown as they are.
const requestSummary = computed(() => {
    if (!props.forRequest || !props.counsellor) return []
    const names = (list) => (list ?? []).map((item) => item.name).filter(Boolean)
    const line = (list) => {
        const all = names(list)
        if (!all.length) return { text: t('counsellors.picker.not_set'), full: '' }
        const shown = all.slice(0, 3).join(', ')
        return { text: all.length > 3 ? tChoice('counsellors.picker.more', all.length - 3, { shown }) : shown, full: all.join(', ') }
    }
    const therapies = props.counsellor.allTherapiesCount ?? 0

    return [
        { label: t('counsellors.picker.therapies'), text: String(therapies), full: '' },
        { label: t('counsellors.picker.profession'), ...line(props.counsellor.profession ? [props.counsellor.profession] : []) },
        { label: t('counsellors.picker.cases'), ...line(props.counsellor.cases) },
        { label: t('counsellors.picker.languages_spoken'), ...line(props.counsellor.languages) },
        { label: t('counsellors.picker.religions'), ...line(props.counsellor.religions) },
    ]
})
function clickedResponse(response) {
    emits('onResponse', response)
}

function goToPage() {
    if (props.visitPage && props.counsellor)
        router.get(route('counsellor.show', { counsellorId: props.counsellor.id}))
}
</script>
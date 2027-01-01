<template>
    <div v-bind="$attrs" class="rounded bg-white shadow-sm p-2 select-none cursor-pointer" :class="fill ? 'w-full' : 'max-w-sm'">
        <div class="text-xs my-2 w-fit ml-auto mr-2 text-gray-600">{{ discussion.createdAt }}</div>
        <div class="capitalize text-gray-600 text-sm sm:text-base font-bold tracking-wide px-2">
            {{ discussion.name }}
        </div>
        <div class="text-gray-600 text-xs sm:text-sm my-1 px-2 py-1 sm:my-2 sm:px-4 sm:py-2 text-center" v-if="computedDescription">
            <span>{{ computedDescription }}</span>
            <span
                @click="() => showMore = !showMore"
                v-if="discussion?.description?.length > 100"
                class="ml-2 cursor-pointer text-xs my-1 text-blue-600 underline">show {{ showMore ? 'less' : 'more' }}</span>
        </div>
        <div class="flex flex-wrap justify-end items-center">
            <button
                type="button"
                v-if="computedCanPerformActions"
                @click="() => showModal('actions')"
                class="ml-1 inline-flex min-h-[44px] items-center px-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
            >show actions</button>
            <button
                type="button"
                v-if="showDetails"
                @click="() => showModal('details')"
                class="ml-1 inline-flex min-h-[44px] items-center px-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
            >show details</button>
        </div>
    </div>

    <DiscussionModal
        :discussion="discussion"
        :show="modalData.type == 'details' && modalData.show"
        @close="closeModal"
        v-if="discussion"
    />
    <DiscussionFormModal
        mode="edit"
        :discussion="discussion"
        :show="modalData.type == 'update' && modalData.show"
        @close="closeModal"
        @saved="(data) => {
            if (data) emits('onUpdate', data)
        }"
        v-if="discussion"
    />
    <MiniModal
        :show="modalData.type == 'actions' && modalData.show"
        title="Discussion actions"
        @close="closeModal"
    >
        <div v-if="modalData.type == 'actions'">

            <div class="p-4 flex flex-col items-center justify-center mx-auto w-[90%] md:w-[75%]">
                <PrimaryButton class="mb-2 text-center" @click="() => showModal('update')">update</PrimaryButton>
                <PrimaryButton class="mb-2 text-center" @click="askDelete">delete</PrimaryButton>
            </div>
        </div>
    </MiniModal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>

<script setup>
import useModal from '@/Composables/useModal';
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DiscussionModal from './DiscussionModal.vue';
import MiniModal from './MiniModal.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import PrimaryButton from './PrimaryButton.vue';
import DiscussionFormModal from './DiscussionFormModal.vue';
import useAlert from '@/Composables/useAlert';
import Alert from './Alert.vue';

const { modalData, closeModal, showModal } = useModal()
// SCRUM-513: deleting is confirmed in its own dialog, over the actions menu (which closes once it's deleted).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function askDelete() {
    ask({
        title: 'Delete this discussion?',
        message: "The discussion is removed for everyone in it. You can't undo this.",
        confirmLabel: 'delete discussion',
    }, () => deleteSession())
}
const { alertData, clearAlertData, setSuccessAlertData } = useAlert()

const emits = defineEmits(['onUpdate', 'onDelete'])

const props = defineProps({
    // SCRUM-515: fill its column (the therapy page's lists) instead of stopping at max-w-sm.
    fill: {
        type: Boolean,
        default: false,
    },
    discussion: {
        default: null
    },
    therapy: {
        default: null
    },
    showActions: {
        default: false
    },
    showDetails: {
        default: false
    }
})

const mainSession = ref(null)
const loading = ref(false)
const showMore = ref(false)

watch(() => props.discussion?.id, () => {
    if (props.discussion?.id) mainSession.value = {...props.discussion}
})

const computedDescription = computed(() => {
    if (!props.discussion?.description) return ''

    if (showMore.value) return props.discussion?.description
    
    return props.discussion?.description?.length > 100 ? props.discussion?.description.slice(0, 100) + '...' : props.discussion?.description
})
const computedCanPerformActions = computed(() => {
    return props.showActions && 
        props.discussion?.addedby?.id && 
        props.discussion?.addedby?.id == usePage().props.auth.user?.counsellor?.id
})

// SCRUM-513: only ever from the delete dialog -- a failure is returned for it to show (it stays open).
async function deleteSession() {
    loading.value = true    

    return await axios.delete(route(`api.discussions.delete`, { discussionId: props.discussion.id }))
        .then((res) => {
            
            setSuccessAlertData({
                message: 'Your discussion has been successfully deleted.',
            })
            emits('onDelete', res.data.discussion)
            closeModal()
        })
        .catch((err) => {
            console.error(err)

            return err.response?.data?.message || err.alert || 'Something unfortunate happened. Please try again later.'
        })
        .finally(() => {
            loading.value = false
        })
}
</script>
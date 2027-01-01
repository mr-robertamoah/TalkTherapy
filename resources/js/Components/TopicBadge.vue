<template>
    <div v-bind="$attrs" class="rounded bg-white shadow-sm p-2 select-none cursor-pointer" :class="fill ? 'w-full' : 'max-w-sm'">
        <div class="text-xs my-2 w-fit ml-auto mr-2 text-gray-600">{{ topic.createdAt }}</div>
        <div class="capitalize text-gray-600 text-sm sm:text-base text-center font-bold tracking-wide px-2">
            {{ topic.name }}
        </div>
        <div class="text-gray-600 text-xs sm:text-sm my-1 px-2 py-1 sm:my-2 sm:px-4 sm:py-2" v-if="topic.description">
            <span>{{ showMore ? topic.description : (topic.description.length > 100 ? topic.description.slice(0, 100) + '...' : topic.description) }}</span>
            <button
                @click.stop="toggleShowMore"
                v-if="topic.description.length > 100"
                class="ml-2 text-xs bg-blue-100 hover:bg-blue-200 text-blue-700 px-2 py-1 rounded transition-colors duration-200"
            >{{ showMore ? 'Show Less' : 'Show More' }}</button>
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

    <TopicModal
        :topic="topic"
        :show="modalData.type == 'details' && modalData.show"
        @close="closeModal"
        v-if="topic"
    />
    <TopicFormModal
        mode="edit"
        :topic="topic"
        :therapy="therapy"
        :show="modalData.type == 'update' && modalData.show"
        @close="closeModal"
        @saved="(data) => {
            if (data) emits('onUpdate', data)
        }"
        v-if="topic"
    />
    <MiniModal
        :show="modalData.type == 'actions' && modalData.show"
        title="Topic actions"
        @close="closeModal"
        v-if="topic"
    >
        <div v-if="modalData.type == 'actions'">

            <div class="p-4 flex flex-col items-center justify-center mx-auto w-[90%] md:w-[75%]">
                <PrimaryButton class="mb-2 text-center" @click="() => {
                    closeModal()
                    showModal('update')
                }">update</PrimaryButton>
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
import TopicModal from './TopicModal.vue';
import MiniModal from './MiniModal.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import PrimaryButton from './PrimaryButton.vue';
import TopicFormModal from './TopicFormModal.vue';
import useAlert from '@/Composables/useAlert';
import Alert from './Alert.vue';
import useShowMore from '@/Composables/useShowMore';

const { modalData, closeModal, showModal } = useModal()
// SCRUM-513: deleting is confirmed in its own dialog, over the actions menu (which closes once it's deleted).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function askDelete() {
    ask({
        title: 'Delete this topic?',
        message: "The topic is removed from this therapy for everyone in it. You can't undo this.",
        confirmLabel: 'delete topic',
    }, () => deleteSession())
}
const { alertData, setAlertData, clearAlertData } = useAlert()
const showMore = ref(false)

function toggleShowMore() {
    showMore.value = !showMore.value
}

const emits = defineEmits(['onUpdate', 'onDelete'])

const props = defineProps({
    // SCRUM-515: fill its column (the therapy page's lists) instead of stopping at max-w-sm.
    fill: {
        type: Boolean,
        default: false,
    },
    topic: {
        default: null
    },
    hasActions: {
        default: true
    },
    showDetails: {
        default: true
    },
    therapy: {
        default: null
    },
})

const mainSession = ref(null)
const loading = ref(false)

watch(() => props.topic?.id, () => {
    if (props.topic?.id) mainSession.value = {...props.topic}
})


const computedCanPerformActions = computed(() => {
    // SCRUM-602 (re-check): a guest or a masked (null) id never matches.
    const viewerId = usePage().props.auth.user?.id
    return props.hasActions && viewerId != null && props.topic?.userId != null && props.topic.userId == viewerId
})

// SCRUM-513: only ever from the delete dialog -- a failure is returned for it to show (it stays open).
async function deleteSession() {
    loading.value = true    

    return await axios.delete(route(`api.topics.delete`, { topicId: props.topic.id }))
        .then((res) => {
            
            setAlertData({
                message: 'Your topic has been successfully deleted.',
                type: 'success',
                show: true,
            })
            emits('onDelete', res.data.topic)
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
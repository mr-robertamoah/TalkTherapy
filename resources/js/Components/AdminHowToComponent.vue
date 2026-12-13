<template>
    <div v-bind="$attrs" class="p-4 bg-gray-50 border border-gray-200 rounded-lg select-none">
        <div class="mb-4 text-gray-800 text-center text-sm font-bold tracking-wide">{{ howTo.name }}</div>
        <div class="text-sm text-gray-600 mx-auto w-[90%]">{{ howTo.description }}</div>
        <div class="my-4 p-2 flex justify-start items-center overflow-hidden overflow-x-auto space-x-3">
            <AdminHowToStepComponent
                v-for="(howToStep, idx) in howTo.howToSteps.sort((a, b) => a.position - b.position)"
                :key="idx"
                :howToStep="howToStep"
                class="w-[250px] sm:w-[400px] shrink-0"
            />
        </div>
        <div class="text-xs text-gray-600 text-end mt-4 mb-2">{{ toDiffForHumans(howTo.createdAt) }}</div>
        <div class="flex flex-col justify-start items-center mt-3">
            
            <div
                @click="() => showActions = !showActions"
                class="text-gray-500 text-xs cursor-pointer hover:bg-gray-300 hover:text-gray-600 p-2 rounded">
                {{ showActions ? 'hide actions' : 'show actions' }}
            </div>
        </div>
        <div class="flex overflow-hidden overflow-x-auto space-x-3 justify-start items-center mt-3" v-if="showActions">
            <PrimaryButton @click="() => showModal('update')">update</PrimaryButton>        
            <DangerButton type="button" @click="askDelete">delete</DangerButton>      
        </div>
    </div>

    <!-- SCRUM-538: deleting the how-to, on the shared confirmation. -->
    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <AdminHowToUpdateModal
        :show="modalData.show && modalData.type == 'update'"
        @close="closeModal"
        @updated="updateHowTo"
        :howTo="howTo"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>

<script setup>
import useAlert from "@/Composables/useAlert"
import useModal from "@/Composables/useModal"
import Alert from "@/Components/Alert.vue"
import AdminHowToUpdateModal from "@/Components/AdminHowToUpdateModal.vue"
import { ref } from "vue"
import DangerButton from "./DangerButton.vue"
import PrimaryButton from "./PrimaryButton.vue"
import ConfirmDialog from "./ConfirmDialog.vue"
import useConfirm from "@/Composables/useConfirm"
import AdminHowToStepComponent from "./AdminHowToStepComponent.vue"
import useLocalDateTimed from "@/Composables/useLocalDateTime"


const { toDiffForHumans } = useLocalDateTimed()
const { alertData, clearAlertData, setSuccessAlertData } = useAlert()
const { modalData, closeModal, showModal } = useModal()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const emits = defineEmits(['deleted', 'updated'])

const props = defineProps({
    howTo: {
        default: null
    }
})

const showActions = ref(false)

function updateHowTo(howTo) {
    emits('updated', howTo)
}
  
// SCRUM-538: asks first; a failure keeps the dialog open with the reason.
function askDelete() {
    ask({
        title: `Delete the '${props.howTo.name}' how-to?`,
        message: "The how-to and all its steps are removed, so no one sees this guided tour any more. You can't undo this.",
        confirmLabel: 'delete how-to',
    }, deleteHowTo)
}

async function deleteHowTo() {
    const res = await axios.delete(route(`admin.how-tos.delete`, { howToId: props.howTo.id }))
    setSuccessAlertData({
        message: `'${props.howTo.name}' how-to has successfully been deleted.`,
    })
    emits('deleted', res.data.howTo)
}

</script>
<script setup>
import { onMounted } from "vue"
import useModal from "@/Composables/useModal"
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import MiniModal from "./MiniModal.vue";
import IndividualTherapyFormModal from "./IndividualTherapyFormModal.vue";
import GroupTherapyFormModal from "./GroupTherapyFormModal.vue";
import { t } from "@/Support/i18n";

const { modalData, closeModal, showModal } = useModal()

const props = defineProps({
    counsellor: {
        default: null
    },
    // SCRUM-33 (TT-4.4c): open the individual therapy form straight away (an invitation's link).
    openIndividualForm: {
        type: Boolean,
        default: false
    },
    // SCRUM-525: an empty list's "next step" opens the form it is about straight away ('individual' | 'group'), with
    // its own words; without it, the button asks which kind first.
    kind: {
        type: String,
        default: null
    },
    label: {
        type: String,
        default: null
    }
})

onMounted(() => {
    if (props.openIndividualForm && props.counsellor) showModal('individual')
})

const emits = defineEmits(['successful'])


function clickedCreate() {
    showModal(props.kind ?? 'mini')
}
</script>

<template>
    <div>
        <PrimaryButton @click="clickedCreate" class="text-center text-nowrap">{{ label ?? t('layout.create_therapy.button') }}</PrimaryButton>
        
        <IndividualTherapyFormModal
            mode="create"
            :show="modalData.show && modalData.type == 'individual'"
            @close="closeModal"
            :counsellor="counsellor"
        />
        
        <GroupTherapyFormModal
            mode="create"
            :show="modalData.show && modalData.type == 'group'"
            @close="closeModal"
        />

        <MiniModal
            :show="modalData.show && modalData.type == 'mini'"
            :title="t('layout.create_therapy.question')"
            @close="closeModal"
        >
            <div class="flex flex-col justify-center items-center">
                <PrimaryButton @click="() => {
                    closeModal()
                    showModal('individual')
                    }" class="mb-4"
                >{{ t('layout.create_therapy.individual') }}</PrimaryButton>
                <PrimaryButton @click="() => {
                    closeModal()
                    showModal('group')
                    }"
                >{{ t('layout.create_therapy.group') }}</PrimaryButton>
            </div>
        </MiniModal>
    </div>
</template>
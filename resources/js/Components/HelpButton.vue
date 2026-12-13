<template>
    <!-- SCRUM-512: a real button, named for screen readers; white on blue-700 (at least 4.5:1). -->
    <button
        v-bind="$attrs"
        type="button"
        :title="t('ui.guided_tours.start', { page })"
        :aria-label="t('ui.guided_tours.start', { page })"
        @click="() => clickedHelp()"
        class="inline-flex w-8 h-8 shrink-0 items-center justify-center rounded-full bg-blue-700 text-sm font-bold text-white hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2"
    ><span aria-hidden="true">?</span></button>

    <GuidedTour
        :start="startHowToTour"
        :tours="howToTour"
        @endTour="endTour"
        :user="user"
    />
    <HelpModal
        :show="modalData.show"
        :page="page"
        @close="closeModal"
        @startTour="startTour"
    />
</template>

<script>
import useGuidedTours from "@/Composables/useGuidedTours";

const { tours, PAGES } = useGuidedTours()
</script>

<script setup>
import useModal from "@/Composables/useModal"
import HelpModal from "./HelpModal.vue";
import { ref } from "vue";
import GuidedTour from "./GuidedTour.vue";
import { t } from "@/Support/i18n";


const { modalData, closeModal, showModal } = useModal()

const startHowToTour = ref(false)
const howToTour = ref(null)

let props = defineProps({
    useLocalTours: {
        type: Boolean,
        default: true
    },
    page: {
        type: String,
        required: true,
        validator: (value) => Object.values(PAGES).includes(value)
    },
    user: {
        type: Object,
        required: null
    }
})

function startTour(howTo) {
    if (!howTo) return
        console.log('here');
        howToTour.value = howTo
    startHowToTour.value = true
}

function endTour() {
    howToTour.value = null
    startHowToTour.value = false
}

function clickedHelp() {
    if (props.useLocalTours) {
        startTour(tours.value.find((tour) => tour.page == props.page ))
        return
    }

    showModal('tour')
}
</script>
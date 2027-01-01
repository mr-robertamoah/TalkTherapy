<template>
    <Modal
        :show="show"
        :title="session.name"
        @close="closeModal"
    >
        <!-- SCRUM-606: compact on a phone -- label/value tiles two to a row, small section headings, tight padding. -->
        <div class="p-3 sm:p-6">
            <div class="w-full space-y-3 sm:space-y-4">
                <section v-if="session.about" :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.about') }}</h3>
                    <p class="text-sm text-gray-700 leading-relaxed whitespace-pre-line break-words">{{ session.about }}</p>
                </section>

                <section :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.details') }}</h3>
                    <dl class="grid grid-cols-2 gap-2 sm:gap-3">
                        <DetailTile :label="t('sessions.details.type')">{{ typeLabel }}</DetailTile>
                        <DetailTile :label="t('sessions.details.payment')">{{ paymentLabel }}</DetailTile>
                        <DetailTile :label="t('sessions.details.status')" class="col-span-2">{{ statusLabel }}</DetailTile>
                    </dl>
                </section>

                <!-- SCRUM-446: an in-person session's attendance -- the register for its counsellor, the viewer's own mark
                     for a client or member. -->
                <SessionAttendanceSection v-if="session.type === 'IN_PERSON'" :session="session" @updated="(updated) => emits('updated', updated)" />

                <section :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.cases') }}</h3>
                    <ul v-if="session.cases?.length" class="flex flex-wrap gap-2">
                        <li v-for="c in session.cases" :key="c.id" :class="CHIP">
                            <span class="text-sm font-medium text-gray-700 capitalize">{{ c.name }}</span>
                            <p v-if="c.about" class="mt-0.5 text-xs text-gray-500 break-words">{{ c.about }}</p>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-gray-500">{{ t('sessions.details.no_cases') }}</p>
                </section>

                <section :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.topics') }}</h3>
                    <ul v-if="session.topics?.length" class="flex flex-wrap gap-2">
                        <li v-for="c in session.topics" :key="c.id" :class="CHIP">
                            <span class="text-sm font-medium text-gray-700 capitalize">{{ c.name }}</span>
                            <p v-if="c.description" class="mt-0.5 text-xs text-gray-500 break-words">{{ c.description }}</p>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-gray-500">{{ t('sessions.details.no_topics') }}</p>
                </section>

                <!-- SCRUM-447 (review): the landmark stays after the pin is cleared, so the section shows for either. -->
                <section v-if="(session.lng && session.lat) || session.landmark" :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.location') }}</h3>
                    <div v-if="session.lng && session.lat" :id="`session_${session.id}`" class="w-full h-[200px] bg-white rounded-lg shadow-sm mb-3"></div>
                    <p v-if="session.landmark" class="text-sm text-gray-600">{{ t('sessions.details.landmark', { landmark: session.landmark }) }}</p>
                    <!-- SCRUM-444: directions, only from a pin the server sent (it hides it from people who can't see it). -->
                    <a
                        v-if="directionsUrl"
                        :href="directionsUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-[44px] items-center mt-2 text-sm font-medium text-blue-700 underline hover:text-blue-900 focus:outline-none focus:ring-2 focus:ring-blue-500 rounded"
                    >{{ t('sessions.details.directions') }}<span class="sr-only"> {{ t('sessions.details.new_tab') }}</span></a>
                </section>

                <section :class="SECTION">
                    <h3 :class="HEADING">{{ t('sessions.details.schedule') }}</h3>
                    <dl class="grid grid-cols-2 gap-2 sm:gap-3">
                        <DetailTile :label="startWord">{{ formatDateTime(session.startTime, WHEN) }}</DetailTile>
                        <DetailTile :label="endWord">{{ formatDateTime(session.endTime, WHEN) }}</DetailTile>
                    </dl>
                    <p v-if="session.createdAt" class="mt-3 text-xs text-gray-500">{{ t('sessions.details.created', { time: toDiffForHumans(session.createdAt) }) }}</p>
                </section>
            </div>
        </div>
    </Modal>
</template>

<script setup>
import { computed } from 'vue';
import DetailTile from '@/Components/DetailTile.vue';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';
import { scheduleWordKeys } from '@/Support/sessionStatus';
import useNow from '@/Composables/useNow';
import useLocalDateTimed from '@/Composables/useLocalDateTime';
import useLocation from '@/Composables/useLocation';
import useMap from '@/Composables/useMap';
import Modal from './Modal.vue';
import SessionAttendanceSection from './SessionAttendanceSection.vue';

const { addMarker, createMap, setMarkerPosition, markerPosition } = useMap();
const { currentLocation, getCurrentLocation } = useLocation();
const { toDiffForHumans } = useLocalDateTimed()

const emits = defineEmits(['close', 'updated'])

const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
    session: {
        default: null
    }
})

// SCRUM-444: no pin (none set, or cleared after 30 days) -- no link.
const directionsUrl = computed(() => {
    const lat = parseFloat(props.session?.lat)
    const lng = parseFloat(props.session?.lng)

    if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return null

    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${lat},${lng}`)}`
})

// SCRUM-606: the shared section look (a solid card, tighter on a phone) and the words for the server's codes.
const SECTION = 'bg-white rounded-lg border border-gray-200 shadow-sm p-3 sm:p-4'
const HEADING = 'mb-2 text-sm font-semibold text-gray-900'
const CHIP = 'min-w-0 max-w-full rounded-md border border-gray-200 bg-gray-50 px-3 py-1.5'
const WHEN = { dateStyle: 'medium', timeStyle: 'short' }
const { formatDateTime } = useFormat()

const STATUS = {
    PENDING: () => t('sessions.status.pending'),
    IN_SESSION: () => t('sessions.status.in_session'),
    IN_SESSION_CONFIRMATION: () => t('sessions.status.in_session_confirmation'),
    HELD: () => t('sessions.status.held'),
    HELD_CONFIRMATION: () => t('sessions.status.held_confirmation'),
    FAILED: () => t('sessions.status.failed'),
    ABANDONED: () => t('sessions.status.abandoned'),
}
const statusLabel = computed(() => STATUS[props.session?.status]?.() ?? props.session?.status)
const typeLabel = computed(() => ({
    ONLINE: () => t('sessions.details.online'),
    IN_PERSON: () => t('sessions.details.in_person'),
})[props.session?.type]?.() ?? props.session?.type)
const paymentLabel = computed(() => ({
    FREE: () => t('sessions.details.free'),
    PAID: () => t('sessions.details.paid'),
})[props.session?.paymentType]?.() ?? props.session?.paymentType)
// SCRUM-606 (re-check): past times say so -- a session running over its end "was to end" (Support/sessionStatus.js).
const now = useNow()
const WORDS = {
    starts: () => t('sessions.details.starts'),
    was_to_start: () => t('sessions.details.was_to_start'),
    started: () => t('sessions.details.started'),
    ends: () => t('sessions.details.ends'),
    was_to_end: () => t('sessions.details.was_to_end'),
    ended: () => t('sessions.details.ended'),
}
const scheduleWords = computed(() => scheduleWordKeys(props.session, now.value))
const startWord = computed(() => WORDS[scheduleWords.value.start]())
const endWord = computed(() => WORDS[scheduleWords.value.end]())

function closeModal() {
    emits('close')
}
</script>
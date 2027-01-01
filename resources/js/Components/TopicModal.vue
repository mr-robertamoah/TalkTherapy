<template>
    <Modal
        :show="show"
        :title="topic.name"
        @close="closeModal"
    >
        <!-- SCRUM-606: compact on a phone -- solid sections, small headings, tight padding. -->
        <div class="p-3 sm:p-6 space-y-3 sm:space-y-4">
            <section v-if="topic.description" :class="SECTION">
                <h3 :class="HEADING">{{ t('therapy.topic_details.description') }}</h3>
                <p class="text-sm text-gray-700 leading-relaxed whitespace-pre-line break-words">{{ topic.description }}</p>
            </section>

            <section :class="SECTION">
                <h3 :class="HEADING">{{ t('therapy.topic_details.sessions') }}</h3>
                <ul v-if="topic.sessions?.length" class="flex flex-wrap gap-2">
                    <li v-for="c in topic.sessions" :key="c.id" class="min-w-0 max-w-full rounded-md border border-gray-200 bg-gray-50 px-3 py-1.5">
                        <span class="text-sm font-medium text-gray-700 capitalize">{{ c.name }}</span>
                        <p v-if="c.about" class="mt-0.5 text-xs text-gray-500 break-words">{{ c.about }}</p>
                        <p v-if="c.startTime" class="mt-0.5 text-xs text-gray-500">{{ formatDate(c.startTime) }}</p>
                    </li>
                </ul>
                <p v-else class="text-sm text-gray-500">{{ t('therapy.topic_details.no_sessions') }}</p>
            </section>

            <dl class="grid grid-cols-2 gap-2 sm:gap-3">
                <DetailTile :label="t('therapy.topic_details.created')">{{ formatDateTime(topic.createdAt, { dateStyle: 'medium', timeStyle: 'short' }) || topic.createdAt }}</DetailTile>
            </dl>
        </div>
    </Modal>
</template>

<script setup>
import Modal from './Modal.vue';
import DetailTile from './DetailTile.vue';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';

const emits = defineEmits(['close'])

const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
    topic: {
        default: null
    }
})

const { formatDate, formatDateTime } = useFormat()
const SECTION = 'bg-white rounded-lg border border-gray-200 shadow-sm p-3 sm:p-4'
const HEADING = 'mb-2 text-sm font-semibold text-gray-900'

function closeModal() {
    emits('close')
}
</script>

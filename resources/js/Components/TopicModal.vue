<template>
    <Modal
        :show="show"
        :title="topic.name"
        @close="closeModal"
    >
        <div class="p-4 sm:p-6 space-y-4">
            <!-- Description Section -->
            <Card v-if="topic.description" as="section">
                <h3 class="text-base font-medium text-gray-900 mb-2">Description</h3>
                <p class="text-gray-700 leading-relaxed">{{ topic.description }}</p>
            </Card>

            <!-- Sessions Section -->
            <Card as="section">
                <h3 class="text-base font-medium text-gray-900 mb-3">Related Sessions</h3>
                <div class="flex flex-wrap gap-3">
                    <template v-if="topic.sessions?.length">
                        <div v-for="c in topic.sessions" :key="c.id"
                             class="bg-gray-50 px-4 py-3 rounded-lg border border-gray-200">
                            <span class="text-gray-700 font-medium capitalize">{{ c.name }}</span>
                            <p v-if="c.about" class="text-sm text-gray-500 mt-1">{{ c.about }}</p>
                            <div v-if="c.startTime" class="text-xs text-gray-500 mt-2">
                                {{ new Date(c.startTime).toLocaleDateString() }}
                            </div>
                        </div>
                    </template>
                    <div v-else class="w-full text-sm text-gray-500">No sessions linked to this topic</div>
                </div>
            </Card>

            <!-- Metadata Section -->
            <Card as="section">
                <h3 class="text-base font-medium text-gray-900 mb-2">Information</h3>
                <span class="text-sm font-medium text-gray-500">Created</span>
                <p class="text-base font-semibold text-gray-800">{{ new Date(topic.createdAt).toLocaleString() }}</p>
            </Card>
        </div>
    </Modal>
</template>

<script setup>
import Modal from './Modal.vue';
import Card from './Card.vue';
import NameAndValue from './NameAndValue.vue';
import PreferenceItem from './PreferenceItem.vue';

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

function closeModal() {
    emits('close')
}
</script>
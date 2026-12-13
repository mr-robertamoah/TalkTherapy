<template>
    <div class="min-w-[200px] sm:min-w-[300px]">
        <template v-if="type == 'session'">
            <SessionBadge 
                :session="item" 
                :therapy="therapy"
                :is-active="isActive"
                :has-actions="hasActions"
                :show-details="showDetails"
                :listen="listen"
                @on-update="(data) => emits('onUpdate', data)"
                @on-delete="(data) => emits('onDelete', data)"
                @on-message-created="(data) => emits('onMessageCreated', data)"
                class="w-full"
            />
        </template>
        <template v-if="type == 'topic'">
            <TopicBadge 
                :topic="item" 
                :therapy="therapy"
                :has-actions="hasActions"
                :show-details="showDetails"
                @on-update="(data) => emits('onUpdate', data)"
                @on-delete="(data) => emits('onDelete', data)"
                @on-message-created="(data) => emits('onMessageCreated', data)"
                class="w-full"
            />
        </template>
    </div>
</template>

<script setup>
import TopicBadge from './TopicBadge.vue'
import SessionBadge from './SessionBadge.vue'

const emits = defineEmits(['onUpdate', 'onDelete', 'onMessageCreated'])

const props = defineProps({
    item: {
        default: null
    },
    therapy: {
        default: null
    },
    isActive: {
        default: false
    },
    listen: {
        default: false
    },
    hasActions: {
        default: true
    },
    showDetails: {
        default: true
    },
    type: {
        default: '',
        type: String
    },
})
</script>
<template>
    <div v-bind="$attrs" class="bg-white rounded-lg p-4 shadow-sm border border-gray-100">
        <div v-if="loading" class="text-xs text-center text-red-600 bg-red-50 p-2 rounded mb-2">Deleting...</div>
        <div class="flex items-start space-x-3">
            <div class="w-8 h-8 bg-blue-600 rounded-full flex items-center justify-center text-white text-xs font-bold">
                {{ comment.username?.charAt(0)?.toUpperCase() || 'U' }}
            </div>
            <div class="flex-1">
                <div class="flex items-center space-x-2 mb-2">
                    <span class="font-semibold text-gray-800 text-sm">@{{ comment.username }}</span>
                    <span class="text-xs text-gray-500">{{ comment.createdAt }}</span>
                </div>
                <div class="text-sm text-gray-700 leading-relaxed bg-gray-50 p-3 rounded-lg">{{ comment.content }}</div>
                <div class="mt-2 flex justify-end" v-if="computedCommented">
                    <button 
                        type="button"
                        @click="askDelete"
                        class="text-xs text-red-600 hover:text-red-800 font-medium transition-colors"
                    >Delete</button>
                </div>
            </div>
        </div>
    </div>

    <!-- SCRUM-538: on the shared confirmation. -->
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
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import useAuth from '@/Composables/useAuth';
import useAlert from '@/Composables/useAlert';
import useConfirm from '@/Composables/useConfirm';
import Alert from './Alert.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import { t } from '@/Support/i18n';


const { goToLogin } = useAuth()
const { alertData, clearAlertData } = useAlert()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const emits = defineEmits(['deleted'])

const props = defineProps({
    comment: {
        default: null
    }
})

const loading = ref(false)

const computedCommented = computed(() => {
    const user = usePage().props.auth.user

    if (!user) return false

    return (user.id == props.comment?.userId) ? true : false
})

// SCRUM-538: asks first; a failure keeps the dialog open with the reason.
function askDelete() {
    ask({
        title: t('ui.confirm_actions.delete_comment.title'),
        message: t('ui.confirm_actions.delete_comment.message'),
        confirmLabel: t('ui.confirm_actions.delete_comment.confirm'),
    }, deleteComment)
}

async function deleteComment() {
    loading.value = true

    try {
        const res = await axios.delete(route('api.comments.delete', { commentId: props.comment.id }))
        emits('deleted', res.data.comment)
    } catch (err) {
        goToLogin(err)
        throw err
    } finally {
        loading.value = false
    }
}
</script>

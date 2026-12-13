<script setup>
// SCRUM-527: one how-to in the admin list (was AdminHowToComponent's card): its name and description, the page it is
// shown on, how many steps it has, and edit / delete in the row. Edit opens the existing update dialog; delete is
// confirmed on the shared dialog. Either way the list is told (`changed`) so the page can reload.
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import AdminHowToUpdateModal from '@/Components/AdminHowToUpdateModal.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import useConfirm from '@/Composables/useConfirm'
import { ref } from 'vue'

const props = defineProps({
    howTo: { type: Object, required: true },
})

const emits = defineEmits(['changed'])

const editing = ref(false)
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

// SCRUM-538: asks first; a failure keeps the dialog open with the reason.
function askDelete() {
    ask({
        title: `Delete the '${props.howTo.name}' how-to?`,
        message: "The how-to and all its steps are removed, so no one sees this guided tour any more. You can't undo this.",
        confirmLabel: 'delete how-to',
    }, async () => {
        await axios.delete(route('admin.how-tos.delete', { howToId: props.howTo.id }))
        emits('changed', `'${props.howTo.name}' how-to has been deleted.`)
    })
}

function updated() {
    editing.value = false
    emits('changed', `'${props.howTo.name}' how-to has been updated.`)
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString() : '--'
}
</script>

<template>
    <AdminRow>
        <AdminCell label="How-to">
            <div class="font-medium text-gray-900 break-words">{{ howTo.name }}</div>
            <p v-if="howTo.description" class="text-xs text-gray-600 line-clamp-2 md:max-w-md" :title="howTo.description">{{ howTo.description }}</p>
        </AdminCell>
        <AdminCell label="Page" half><span class="break-all">{{ howTo.page || '--' }}</span></AdminCell>
        <AdminCell label="Steps" half>{{ howTo.howToSteps?.length ?? 0 }}</AdminCell>
        <AdminCell label="Created" half><span class="whitespace-nowrap">{{ formatDate(howTo.createdAt) }}</span></AdminCell>
        <AdminCell actions>
            <AdminActionButton :aria-label="`Edit the '${howTo.name}' how-to`" @click="editing = true">Edit</AdminActionButton>
            <AdminActionButton tone="danger" :aria-label="`Delete the '${howTo.name}' how-to`" @click="askDelete">Delete</AdminActionButton>
        </AdminCell>
    </AdminRow>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <AdminHowToUpdateModal
        v-if="editing"
        :show="editing"
        :how-to="howTo"
        @close="editing = false"
        @updated="updated"
    />
</template>

<template>
    <div class="rounded p-2" v-bind="$attrs">
        <div
            class="w-full flex justify-between items-center mr-2 text-xs mb-2"
        >
            <div class="text-xs text-gray-400 text-end my-2">{{ link.createdAt }}</div>
            <div class="flex justify-center items-center gap-2">
                <div
                    v-if="status"
                    class="p-1 rounded w-full ml-auto text-xs text-center"
                    :class="[!['deleting', 'deactivating'].includes(status) ? 'bg-green-200 text-green-600' : 'bg-red-200 text-red-600']"
                >{{ status }}</div>
                <div
                    class="p-1 rounded w-fit ml-auto text-xs"
                    :class="{'bg-blue-200 text-blue-600': link.state == 'ACTIVE', 'bg-red-200 text-red-600': link.state == 'IN_ACTIVE'}"
                >{{ computedState }}</div>
            </div>
        </div>
        <div v-if="displayDetails" class="py-2">
            <div class="text-gray-600 font-bold mb-1">Details</div>
            <div class="flex gap-2 ml-2">
                <div
                    class="flex justify-center items-center p-2 rounded bg-gray-800"
                    v-if="link.to"
                >
                    to: <span class="ml-2" 
                            :class="{'capitalize': link.to.isCounsellor}"
                        >
                            {{ link.to.isCounsellor ? link.to.name : link.to.username }}
                        </span>
                </div>
                <div
                    class="flex justify-center items-center p-2 rounded bg-gray-800"
                >
                    for: <span class="capitalize ml-2">{{ link.forType }}</span>
                </div>
            </div>
            <div
                v-if="link.to" 
                class="text-xs text-gray-400 text-center my-2">Only this {{ link.to.isCounsellor ? 'counsellor' : 'user' }} can use this link.</div>
            <div
                v-else
                class="text-xs text-gray-400 text-center my-2">All counsellors can use this link.</div>
        </div>
        <div class="flex justify-start items-center space-x-2 text-sm text-gray-600 overflow-hidden overflow-x-auto">
            <div class="flex justify-end my-2">
                <CopyIcon
                    @click="copyLink"
                    title="copy"
                    class="cursor-pointer w-5 h-5 text-green-600"/>
            </div>
            <div class="underline text-xs text-blue-600 text-ellipsis">{{ linkUrl }}</div>
        </div>
        <div class="flex flex-wrap justify-end space-x-2 items-center" v-show="!loading">
            <button
                v-if="link.to || link.forType"
                type="button"
                @click="() => displayDetails= !displayDetails"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600"
            >{{ displayDetails ? 'hide' : 'show' }} details</button>
            <button
                v-if="link.state == 'IN_ACTIVE' && link.canReactivate !== false"
                type="button"
                @click="changeStatus"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600"
            >activate</button>
            <button
                v-if="link.state == 'ACTIVE'"
                type="button"
                @click="changeStatus"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-red-600"
            >deactivate</button>
            <!-- A real button, so focus can return to it when the dialog closes (SCRUM-538). -->
            <button
                type="button"
                @click="askDelete"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-red-600"
            >delete</button>
        </div>
    </div>

    <!-- SCRUM-538: deleting the link, on the shared confirmation. -->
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
import { ref } from 'vue';
import CopyIcon from '../Icons/CopyIcon.vue'
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import useAuth from '@/Composables/useAuth';
import { t } from '@/Support/i18n';
import Alert from './Alert.vue';
import useAlert from '@/Composables/useAlert';
import useAppLink from '@/Composables/useAppLink';
import { computed } from 'vue';


const { alertData, clearAlertData } = useAlert()
const { changeLinkStatus } = useAppLink()
const { goToLogin } = useAuth()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const emits = defineEmits(['updated', 'deleted'])

const props = defineProps({
    link: {
        default: null
    }
})

const displayDetails = ref(false)
const loading = ref(false)
const status = ref('')

// The link on this app's own address (not a hard-coded production domain), so a copied link works
// wherever the app runs.
const linkUrl = computed(() => `${window.location.origin}${route('links.get', { uuid: props.link.uuid }, false)}`)

const computedState = computed(() => {
    return props.link?.state == 'ACTIVE' ? 'active' : 'inactive'
})

function showDetails() {
    displayDetails.value = true
}

function hideDetails() {
    displayDetails.value = false
}

// SCRUM-538: asks first; a failure keeps the dialog open with the reason (so the request is made here, not through
// useAppLink's deleteLink, which turns a failure into a toast).
function askDelete() {
    ask({
        title: t('ui.confirm_actions.delete_link.title'),
        message: t('ui.confirm_actions.delete_link.message'),
        confirmLabel: t('ui.confirm_actions.delete_link.confirm'),
    }, deleteTheLink)
}

async function deleteTheLink() {
    loading.value = true
    status.value = 'deleting'

    try {
        const res = await axios.post(route('api.links.delete', { linkId: props.link.id }))
        emits('deleted', res.data.link)
    } catch (err) {
        goToLogin(err)
        throw err
    } finally {
        loading.value = false
        status.value = ''
    }
}

function copyLink() {
    status.value = 'copying'
    setTimeout(() => {
        status.value = 'copied.'
    }, 1000)
    navigator.clipboard.writeText(linkUrl.value)
    setTimeout(() => {
        status.value = ''
    }, 2000)
}

async function changeStatus() {
    loading.value = true
    status.value = props.link.state == 'ACTIVE' ? 'deactivating' : 'activating'

    const link = await changeLinkStatus({linkId: props.link.id})

    loading.value = false
    status.value = ''

    if (!link) return

    emits('updated', link)
}

</script>
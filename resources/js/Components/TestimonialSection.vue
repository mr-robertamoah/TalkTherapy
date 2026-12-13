<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.testimonials.title') }}</h2>

            <FormLoader :text="t('profile.testimonials.getting')" :show="loading && !modalData.type"/>

            <div 
                v-if="testimonial"
                class="mt-2 flex flex-col justify-center items-start"
            >
                <div class="text-base"><span class="text-indigo-700 font-bold">@{{ testimonial.addedby.username }}</span></div>
                <div class="text-lg text-gray-600">{{ testimonial.addedby.fullName ?? testimonial.addedby.name }} ({{ testimonial.by }})</div>
                <div class="text-gray-600 text-sm tracking-wide mt-4 p-3 bg-gray-50 border border-gray-200 rounded-md">
                    <p>
                        {{ testimonial.content }}
                    </p>
                </div>
            </div>

            <template v-else>
                <div v-if="computedCanAdd" class="text-sm text-gray-600 mt-2">
                    {{ t('profile.testimonials.empty_own') }}
                </div>

                <div v-else class="text-sm text-gray-600 mt-2">
                    {{ t('profile.testimonials.empty') }}
                </div>

                <CardActions v-if="!loading && computedCanAdd">
                    <PrimaryButton @click="() => showModal('add')">{{ t('profile.testimonials.add') }}</PrimaryButton>
                </CardActions>
            </template>

            <CardActions v-if="!loading && computedIsByYou">
                <PrimaryButton @click="() => showModal('update')">{{ t('profile.testimonials.update') }}</PrimaryButton>
                <DangerButton type="button" @click="askDelete">{{ t('profile.testimonials.delete') }}</DangerButton>
            </CardActions>
        </header>

        <Alert
            :show="alertData.show"
            :type="alertData.type"
            :message="alertData.message"
            :time="alertData.time"
            @close="clearAlertData"
        />

        <!-- SCRUM-538: deleting the testimonial, on the shared confirmation. -->
        <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

        <UpdateTestimonialModal
            :show="modalData.show && modalData.type == 'update'"
            :testimonial="testimonial"
            @on-success="(data) => {
                testimonial = data
            }"
            @close-modal="closeModal"
        />
        
        <CreateTestimonialModal
            :show="modalData.show && modalData.type == 'add'"
            @close-modal="closeModal"
            @on-success="(data) => {
                if (byId == data.addedby.id && byType == data.by)
                    testimonial = data
            }"
        />
    </section>
</template>

<script setup>
import useAlert from '@/Composables/useAlert';
import useAuth from '@/Composables/useAuth';
import { onBeforeMount, ref } from 'vue';
import Alert from './Alert.vue';
import FormLoader from './FormLoader.vue';
import UpdateTestimonialModal from './UpdateTestimonialModal.vue';
import DangerButton from './DangerButton.vue';
import useModal from '@/Composables/useModal';
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import CreateTestimonialModal from './CreateTestimonialModal.vue';
import { computed } from 'vue';
import PrimaryButton from './PrimaryButton.vue';
import CardActions from './CardActions.vue';
import { usePage } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
const { modalData, showModal, closeModal } = useModal()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()
const { alertData, clearAlertData, setSuccessAlertData, setFailedAlertData } = useAlert ()

const user = usePage().props.auth.user

const props = defineProps({
    addedby: {
        default: null
    },
    byType: {
        default: null
    },
    byId: {
        default: null
    }
})

onBeforeMount(() => {
    getTestimonial()
})

const loading = ref(false)
const testimonial = ref(null)

const computedIsByYou = computed(() => {
    return !!testimonial.value && testimonial.value?.by == props.byType && testimonial.value?.addedby?.id == props.byId
})
const computedCanAdd = computed(() => {
    return 'User' == props.byType && user?.id == props.byId || 'Counsellor' == props.byType && user?.counsellor?.id == props.byId
})

async function getTestimonial() {
    loading.value = true

    await axios.get(route(`api.testimonials`, { addedbyType: props.byType, addedbyId: props.byId }))
        .then((res) => {
            console.log(res)
            testimonial.value = res.data.data?.length ? res.data.data[0] : null
        })
        .catch((err) => {
            console.log(err)
            goToLogin(err)

            if (err.response?.data?.message) {
                setFailedAlertData({
                    message: err.response.data.message,
                })
                return
            }

            setFailedAlertData({
                message: t('common.errors.try_later'),
            })
        })

    loading.value = false
}

// SCRUM-538: asks first; a failure keeps the dialog open with the reason.
function askDelete() {
    ask({
        title: t('profile.testimonials.delete_title'),
        message: t('profile.testimonials.delete_confirm'),
        confirmLabel: t('profile.testimonials.delete'),
        cancelLabel: t('profile.testimonials.cancel'),
    }, deleteTestimonial)
}

async function deleteTestimonial() {
    if (!testimonial.value?.id) return

    try {
        await axios.delete(route(`api.testimonials.delete`, { testimonialId: testimonial.value.id }))
    } catch (err) {
        goToLogin(err)
        throw err
    }

    setSuccessAlertData({
        message: t('profile.testimonials.deleted'),
    })
    testimonial.value = null
}

</script>
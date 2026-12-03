<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.testimonials.title') }}</h2>

            <FormLoader :text="t('profile.testimonials.getting')" :show="loading && !modalData.type"/>

            <div 
                v-if="testimonial"
                class="mt-2 flex flex-col justify-center items-start"
            >
                <div class="text-base"><span class="bg-gradient-to-br from-blue-800 to-violet-500 bg-clip-text text-transparent font-bold">@{{ testimonial.addedby.username }}</span></div>
                <div class="text-lg text-gray-600">{{ testimonial.addedby.fullName ?? testimonial.addedby.name }} ({{ testimonial.by }})</div>
                <div class="text-gray-600 text-sm tracking-wide mt-4 text-justify p-2 bg-gray-200 rounded">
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
                <DangerButton @click="() => showModal('delete')">{{ t('profile.testimonials.delete') }}</DangerButton>
            </CardActions>
        </header>

        <Alert
            :show="alertData.show"
            :type="alertData.type"
            :message="alertData.message"
            :time="alertData.time"
            @close="clearAlertData"
        />

        <MiniModal
            :show="modalData.type == 'delete' && modalData.show"
            @close="closeModal"
        >
            <div>
                <div class="text-red-700 text-center font-bold tracking-wide">{{ t('profile.testimonials.delete_title') }}</div>
                <hr class="my-2">
                <FormLoader :danger="true" :show="loading && modalData.type == 'delete'" :text="t('profile.testimonials.deleting')"/>
                <div class="text-red-700 my-4 w-[90%] mx-auto text-center">{{ t('profile.testimonials.delete_confirm') }}</div>
                <div class="flex p-4 items-center justify-end mx-auto w-[90%] md:w-[75%]">
                    <PrimaryButton @click="closeModal">{{ t('profile.testimonials.cancel') }}</PrimaryButton>
                    <DangerButton class="ml-2" @click="deleteTestimonial">{{ t('profile.testimonials.delete') }}</DangerButton>
                </div>
            </div>
        </MiniModal>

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
import MiniModal from './MiniModal.vue';
import CreateTestimonialModal from './CreateTestimonialModal.vue';
import { computed } from 'vue';
import PrimaryButton from './PrimaryButton.vue';
import CardActions from './CardActions.vue';
import { usePage } from '@inertiajs/vue3';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
const { modalData, showModal, closeModal } = useModal()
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

async function deleteTestimonial() {
    if (!testimonial.value?.id) return
    loading.value = true    

    await axios.delete(route(`api.testimonials.delete`, { testimonialId: testimonial.value.id }))
        .then((res) => {
            console.log(res)
            
            setSuccessAlertData({
                message: t('profile.testimonials.deleted'),
            })

            testimonial.value = null
            closeModal()
        })
        .catch((err) => {
            console.log(err)
            if (err.response?.data?.message) {
                setFailedAlertData({
                    message: err.response.data.message,
                })
                return
            }

            if (err.alert) {
                setFailedAlertData({
                    message: err.alert,
                })
                return
            }

            setFailedAlertData({
                message: t('common.errors.try_later'),
            })
        })
        .finally(() => {
            loading.value = false
        })
}

</script>
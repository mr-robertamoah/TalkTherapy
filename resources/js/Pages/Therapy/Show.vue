<script setup>
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue';
import GroupVideoConsentModal from '@/Components/GroupVideoConsentModal.vue';
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue';
import useLoader from '@/Composables/useLoader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageSection from '@/Components/PageSection.vue';
import CreateTherapyButton from '@/Components/CreateTherapyButton.vue';
import { t } from '@/Support/i18n';
import { Head, usePage } from '@inertiajs/vue3'
import { computed } from 'vue';
import { onBeforeMount, provide, ref, watch } from 'vue';


const props = defineProps({
    therapies: {
        default: []
    },
    groupTherapies: {
        default: []
    }
})

const newTherapy = ref(null)
const newGroupTherapy = ref(null)
const videoConsentGroup = ref(null)
const wardTherapies = ref({
    individual: { data: [], page: 1 },
    group: { data: [], page: 1 }
})
const counsellorTherapies = ref({
    individual: { data: [], page: 1 },
    group: { data: [], page: 1 }
})
const therapies = ref({
    individual: { data: [], page: 1 },
    group: { data: [], page: 1 }
})
const { loader, showLoader, hideLoader } = useLoader()

onBeforeMount(() => {
    loadContent()
})

watch(() => newTherapy.value, () => {
    if (newTherapy.value)
        therapies.value.data = [newTherapy.value, ...therapies.value.data]
})
watch(() => newGroupTherapy.value, () => {
    if (newGroupTherapy.value)
        groupTherapies.value.data = [newGroupTherapy.value, ...groupTherapies.value.data]
})

const computedUser = computed(() => {
    return usePage().props.auth.user
})

provide('onCreatedNewTherapy', { newTherapy, updateNewTherapy })

function updateNewTherapy(value) {
    newTherapy.value = value
}

provide('onCreatedNewGroupTherapy', { newGroupTherapy, updateNewGroupTherapy })

function updateNewGroupTherapy(value) {
    newGroupTherapy.value = value
}

async function getIndividualCounsellorTherapies() {
    if (!counsellorTherapies.value.individual.page || !computedUser.value?.counsellor) return

    showLoader('counsellor therapies')
    await axios.get(route('api.therapies.counsellor', {page: counsellorTherapies.value.individual.page}))
        .then((res) => {
            if (counsellorTherapies.value.individual.page == 1)
                counsellorTherapies.value.individual.data = []
            
            counsellorTherapies.value.individual.data = [
                ...counsellorTherapies.value.individual.data,
                ...res.data.data,
            ]

            updatePage(res, counsellorTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

async function getIndividualWardTherapies() {
    if (!wardTherapies.value.individual.page || !computedUser.value?.isGuardian) return

    showLoader('ward therapies')
    await axios.get(route('api.therapies.ward', {page: wardTherapies.value.individual.page}))
        .then((res) => {
            if (wardTherapies.value.individual.page == 1)
                wardTherapies.value.individual.data = []
            
            wardTherapies.value.individual.data = [
                ...wardTherapies.value.individual.data,
                ...res.data.data,
            ]

            updatePage(res, wardTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

async function getIndividualTherapies() {
    if (!therapies.value.individual.page) return

    showLoader('user therapies')
    await axios.get(route('api.therapies.user', {page: therapies.value.individual.page}))
        .then((res) => {
            if (therapies.value.individual.page == 1)
                therapies.value.individual.data = []
            
            therapies.value.individual.data = [
                ...therapies.value.individual.data,
                ...res.data.data,
            ]

            updatePage(res, therapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

async function getGroupCounsellorTherapies() {
    if (!counsellorTherapies.value.group.page || !computedUser.value?.counsellor) return

    showLoader('counsellor therapies')
    await axios.get(route('api.group.therapies.counsellor', {page: counsellorTherapies.value.group.page}))
        .then((res) => {
            if (counsellorTherapies.value.group.page == 1)
                counsellorTherapies.value.group.data = []
            
            counsellorTherapies.value.group.data = [
                ...counsellorTherapies.value.group.data,
                ...res.data.data,
            ]

            updatePage(res, counsellorTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

async function getGroupWardTherapies() {
    if (!wardTherapies.value.group.page || !computedUser.value?.isGuardian) return

    showLoader('ward therapies')
    await axios.get(route('api.group.therapies.ward', {page: wardTherapies.value.group.page}))
        .then((res) => {
            if (wardTherapies.value.group.page == 1)
                wardTherapies.value.group.data = []
            
            wardTherapies.value.group.data = [
                ...wardTherapies.value.group.data,
                ...res.data.data,
            ]

            updatePage(res, wardTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

async function getGroupTherapies() {
    if (!therapies.value.group.page) return

    showLoader('user therapies')
    await axios.get(route('api.group.therapies.user', {page: therapies.value.group.page}))
        .then((res) => {
            if (therapies.value.group.page == 1)
                therapies.value.group.data = []
            
            therapies.value.group.data = [
                ...therapies.value.group.data,
                ...res.data.data,
            ]

            updatePage(res, therapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            hideLoader()
        })
}

function loadContent() {
    wardTherapies.value.individual.page = 1
    wardTherapies.value.group.page = 1
    counsellorTherapies.value.individual.page = 1
    counsellorTherapies.value.group.page = 1
    therapies.value.individual.page = 1
    therapies.value.group.page = 1

    getIndividualCounsellorTherapies()
    getGroupCounsellorTherapies()
    getIndividualWardTherapies()
    getGroupWardTherapies()
    getIndividualTherapies()
    getGroupTherapies()
}

function updatePage(res, items, type = 'individual') {
    if (res.data?.links?.next) items.value[type].page += 1
    else items.value[type].page = 0
}
</script>

<template>
    <Head :title="t('therapies.title')" />

    <AuthenticatedLayout>
        <div class="pt-6 pb-12">
                    
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mb-6" v-if="$page.props.auth.user?.counsellor">
                <PageSection :title="t('therapies.counsellor.title')">
                    <div>
                        <div 
                            v-if="loader.show && loader.type == 'counsellor therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.individual') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="counsellorTherapies.individual.data?.length">
                                <MiniTherapyComponent
                                    v-for="therapy in counsellorTherapies.individual.data"
                                    :key="therapy.id"
                                    :therapy="therapy"
                                    :show-go-to="true"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                />

                                <button
                                    type="button"
                                    @click="getIndividualCounsellorTherapies"
                                    v-if="counsellorTherapies.individual.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.counsellor.empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><a :href="route('public.therapies')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('therapies.browse') }}</a></div>
                            </div>
                        </div>
                    </div>
                    <div class="mt-6">
                        <div 
                            v-if="loader.show && loader.type == 'counsellor group therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.group') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="counsellorTherapies.group.data?.length">
                                <MiniGroupTherapyComponent
                                    v-for="therapy in counsellorTherapies.group.data"
                                    :key="therapy.id"
                                    :groupTherapy="therapy"
                                    :show-go-to="true"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                />

                                <button
                                    type="button"
                                    @click="getGroupCounsellorTherapies"
                                    v-if="counsellorTherapies.group.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.counsellor.groups_empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><a :href="route('public.therapies')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('therapies.find_group') }}</a><CreateTherapyButton kind="group" :label="t('therapies.start_group')" /></div>
                            </div>
                        </div>
                    </div>
                </PageSection>
            </div>
                    
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mb-6" v-if="$page.props.auth.user?.isGuardian">
                <PageSection :title="t('therapies.wards.title')">
                    <div>
                        <div 
                            v-if="loader.show && loader.type == 'ward therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.individual') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="wardTherapies.individual.data?.length">
                                <MiniTherapyComponent
                                    v-for="therapy in wardTherapies.individual.data"
                                    :key="therapy.id"
                                    :therapy="therapy"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                />

                                <button
                                    type="button"
                                    @click="getIndividualWardTherapies"
                                    v-if="wardTherapies.individual.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.wards.empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><a :href="route('guardian.wards')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('therapies.wards.go') }}</a></div>
                            </div>
                        </div>
                    </div>
                    <div class="mt-6">
                        <div 
                            v-if="loader.show && loader.type == 'ward therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.group') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="wardTherapies.group.data?.length">
                                <!-- SCRUM-313: a guardian answers their ward's group video consent here. -->
                                <div
                                    v-for="therapy in wardTherapies.group.data"
                                    :key="therapy.id"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                >
                                    <MiniGroupTherapyComponent :groupTherapy="therapy" />
                                    <div class="mt-2 text-center">
                                        <button
                                            type="button"
                                            class="text-sm font-medium text-orange-700 hover:underline"
                                            @click="videoConsentGroup = therapy"
                                        >{{ t('therapies.wards.video_consent') }}</button>
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    @click="getGroupWardTherapies"
                                    v-if="wardTherapies.group.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.wards.groups_empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><a :href="route('guardian.wards')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('therapies.wards.go') }}</a></div>
                            </div>
                        </div>
                    </div>
                </PageSection>
            </div>
                    
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <PageSection :title="t('therapies.client.title')">
                    <div>
                        <div 
                            v-if="loader.show && loader.type == 'user therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.individual') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="therapies.individual.data?.length">
                                <MiniTherapyComponent
                                    v-for="therapy in therapies.individual.data"
                                    :key="therapy.id"
                                    :therapy="therapy"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                />

                                <button
                                    type="button"
                                    @click="getIndividualTherapies"
                                    v-if="therapies.individual.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.client.empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><CreateTherapyButton kind="individual" :label="t('therapies.start')" /></div>
                            </div>
                        </div>
                    </div>
                    <div>
                        <div 
                            v-if="loader.show && loader.type == 'user therapies'" 
                            class="text-center text-sm w-full my-4 text-gray-600"
                        role="status"
                        >{{ t('therapies.loading') }}</div>
                        <h3 class="text-base font-medium text-gray-900">{{ t('therapies.group') }}</h3>
                        <div class="mt-2 pb-4 overflow-x-auto flex gap-5 items-stretch">
                            <template v-if="therapies.group.data?.length">
                                <MiniGroupTherapyComponent
                                    v-for="therapy in therapies.group.data"
                                    :key="therapy.id"
                                    :groupTherapy="therapy"
                                    class="w-[280px] sm:w-[320px] shrink-0"
                                />

                                <button
                                    type="button"
                                    @click="getGroupTherapies"
                                    v-if="therapies.group.page"
                                    class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                                >{{ t('therapies.more') }}</button>
                            </template>
                            <div v-else class="w-full my-2 space-y-3 text-sm text-gray-600">
                                <p>{{ t('therapies.client.groups_empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4"><a :href="route('public.therapies')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('therapies.find_group') }}</a><CreateTherapyButton kind="group" :label="t('therapies.start_group')" /></div>
                            </div>
                        </div>
                    </div>
                </PageSection>
            </div>
        </div>
        <GroupVideoConsentModal
            :show="!!videoConsentGroup"
            :group-therapy="videoConsentGroup"
            @close="videoConsentGroup = null"
        />
    </AuthenticatedLayout>
</template>
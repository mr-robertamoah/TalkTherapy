<script setup>
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue';
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue';
import PostFormModal from '@/Components/PostFormModal.vue';
import CounsellorCard from '@/Components/CounsellorCard.vue';
import HelpButton from '@/Components/HelpButton.vue';
import PostComponent from '@/Components/PostComponent.vue';
import PostModal from '@/Components/PostModal.vue';
import CounsellorCardLoader from '@/Components/PlaceholderLoaders/CounsellorCardLoader.vue';
import TherapyCardLoader from '@/Components/PlaceholderLoaders/TherapyCardLoader.vue';
import PostCardLoader from '@/Components/PlaceholderLoaders/PostCardLoader.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed, onBeforeMount, provide, ref, watch, watchEffect } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import useModal from '@/Composables/useModal';
import useAlert from '@/Composables/useAlert';
import Alert from '@/Components/Alert.vue';
import GuidedTour from '@/Components/GuidedTour.vue';
import useGuidedTours from '@/Composables/useGuidedTours';
import PaymentRequiredBanner from '@/Components/PaymentRequiredBanner.vue';
import Card from '@/Components/Card.vue';
import CreateTherapyButton from '@/Components/CreateTherapyButton.vue';
// SCRUM-525: every line is worded through lang/ (home.*, with guest.home.* and counsellors.home.*).
import { t } from '@/Support/i18n';


const { modalData, showModal, closeModal } = useModal()
const { alertData, clearAlertData, setFailedAlertData } = useAlert()

// Both counsellor sections: one scrolling row of equal-height cards (items-stretch), the same card width.
const counsellorRow = 'mx-2 flex items-stretch gap-4 overflow-x-auto px-4 pb-6'
const counsellorCardWidth = 'w-[240px] shrink-0'
const { PAGES } = useGuidedTours()

const props = defineProps({
    recentTherapies: {
        default: []
    },
    recentGroupTherapies: {
        default: []
    },
    // SCRUM-476: the latest month's Counsellors of the month this viewer may see.
    recognisedCounsellors: {
        default: []
    },
    post: {
        default: null
    },
    alert: {
        default: null
    },
    paymentRequired: {
        type: Boolean,
        default: false,
    },
    paymentRequiredTherapyId: {
        default: null,
    },
    // TT-7.5b-b5/SCRUM-269: sibling flash prop for a GroupTherapy-triggered redirect (see
    // GroupTherapyController::redirectForPaymentRequired(), TT-7.5b-b2) -- a GroupTherapy id
    // isn't in the same id-space as a Therapy id, so it can't reuse paymentRequiredTherapyId.
    paymentRequiredGroupTherapyId: {
        default: null,
    },
    paymentRequiredMessage: {
        type: String,
        default: '',
    },
    // SCRUM-564: that payment would be simulated -- the banner says it's free and reads "Continue".
    paymentRequiredSimulated: {
        type: Boolean,
        default: false,
    },
    // SCRUM-624: a minor with a guardian to ask can ask them to pay from the banner.
    paymentRequiredGuardianAsk: {
        type: Object,
        default: null,
    },
})

// TT-7.5b-b5/SCRUM-269: the two flash props above are mutually exclusive (a single redirect is
// ever either Therapy- or GroupTherapy-triggered) -- resolves which one PaymentRequiredBanner
// should actually target.
const paymentRequiredPayableId = computed(() => props.paymentRequiredTherapyId ?? props.paymentRequiredGroupTherapyId)
const paymentRequiredPayableType = computed(() => props.paymentRequiredGroupTherapyId ? 'group' : 'individual')

const newTherapy = ref(null)
const newGroupTherapy = ref(null)
const getting = ref({ show: false, type: '' })
const loading = ref(true)
const recentTherapies = ref([])
const recentGroupTherapies = ref([])
const posts = ref({ data: [], page: 1 })
const randomTherapies = ref({ data: [], page: 1 })
const randomGroupTherapies = ref({ data: [], page: 1 })
const randomCounsellors = ref({ data: [], page: 1 })

// SCRUM-113: one seed for this visit, so ranked lists keep their order while paging (no repeats).
const visitSeed = Math.floor(Math.random() * 2147483646) + 1

watch(() => newTherapy.value, () => {
    if (newTherapy.value)
        recentTherapies.value = [newTherapy.value, ...recentTherapies.value]
})
watch(() => newGroupTherapy.value, () => {
    if (newGroupTherapy.value)
        recentGroupTherapies.value = [newGroupTherapy.value, ...recentGroupTherapies.value]
})
watch(() => usePage().props.auth.user?.id, () => {
    loadContent()
})
// Pages that send someone home with a reason (Redirect::route('home')->withErrors(['alert' => ...]): not a
// counsellor, not an adult guardian, a help chat that's gone...) -- the reason is said here, not swallowed.
watch(() => usePage().props.errors?.alert, (message) => {
    if (message) setFailedAlertData({ message })
}, { immediate: true })
watchEffect(() => {
    if (props.post?.id || props.post?.data?.id)
        showPost()

    if (props.alert)
        showAlert()
})

onBeforeMount(() => {
    if (props.recentTherapies?.length)
        recentTherapies.value = [...props.recentTherapies]
    
    if (props.recentTherapies?.data?.length)
        recentTherapies.value = [...props.recentTherapies.data]

    if (props.recentGroupTherapies?.length)
        recentGroupTherapies.value = [...props.recentGroupTherapies]
    
    if (props.recentGroupTherapies?.data?.length)
        recentGroupTherapies.value = [...props.recentGroupTherapies.data]

    loadContent()
})

provide('onCreatedNewTherapy', { newTherapy, updateNewTherapy })
provide('onCreatedNewGroupTherapy', { newGroupTherapy, updateNewGroupTherapy })

// Every card carries its month; it is the same month for all of them.
const recognisedMonth = computed(() => props.recognisedCounsellors?.[0]?.month ?? null)
const computedCanCreatePost = computed(() => {
    const user = usePage().props.auth.user

    if (!user) return false

    if (user.isAdmin) return true

    return (!!user.counsellor) ? true : false
})

// SCRUM-392: joining from a public card updates its member count and puts the group first in
// "Your Recent Group Therapies", without reloading the rows.
function joinedGroup(group, { joined, membersCount }) {
    if (!joined) return
    // `group` is this page's own row (from randomGroupTherapies).
    group.membersCount = membersCount ?? (group.membersCount ?? 0) + 1
    // Shaped like the server's recent rows (no card button or match mark), and still three at most.
    const { viewer, membersCount: _count, ...own } = group
    recentGroupTherapies.value = [own, ...recentGroupTherapies.value.filter((item) => item.id !== group.id)].slice(0, 3)
}

function updateNewTherapy(value) {
    newTherapy.value = value
}

function updateNewGroupTherapy(value) {
    newGroupTherapy.value = value
}

function updatePage(res, items) {
    if (res.data?.links?.next) items.value.page += 1
    else items.value.page = 0
}

function loadContent() {
    loading.value = true
    randomCounsellors.value.page = 1
    randomTherapies.value.page = 1
    randomGroupTherapies.value.page = 1
    posts.value.page = 1

    Promise.all([
        getRandomCounsellors(),
        getRandomTherapies(),
        getRandomGroupTherapies(),
        getPosts()
    ]).finally(() => {
        loading.value = false
    })
}

function showAlert() {
    setFailedAlertData({
        message: props.alert,
    })
}

async function getRandomCounsellors() {
    if (!randomCounsellors.value.page) return

    setGetting('counsellors')
    await axios.get(route('api.counsellors.random', { page: randomCounsellors.value.page, seed: visitSeed }))
        .then((res) => {
            if (randomCounsellors.value.page == 1)
                randomCounsellors.value.data = []
            
            randomCounsellors.value.data = [
                ...randomCounsellors.value.data,
                ...res.data.data,
            ]

            updatePage(res, randomCounsellors)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            clearGetting()
        })
}

async function getPosts() {
    if (!posts.value.page) return

    setGetting('posts')
    await axios.get(route('api.posts', {page: posts.value.page}))
        .then((res) => {
            if (posts.value.page == 1)
                posts.value.data = []
            
            posts.value.data = [
                ...posts.value.data,
                ...res.data.data,
            ]

            updatePage(res, posts)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            clearGetting()
        })
}

function getRandomTherapies() {
    if (!randomTherapies.value.page) return

    setGetting('therapies')
    axios.get(route('api.therapies.random', { page: randomTherapies.value.page, seed: visitSeed }))
        .then((res) => {
            if (randomTherapies.value.page == 1)
                randomTherapies.value.data = []
            
            randomTherapies.value.data = [
                ...randomTherapies.value.data,
                ...res.data.data,
            ]

            updatePage(res, randomTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            clearGetting()
        })
}

function getRandomGroupTherapies() {
    if (!randomGroupTherapies.value.page) return

    setGetting('group-therapies')
    axios.get(route('api.group.therapies.random', { page: randomGroupTherapies.value.page, seed: visitSeed }))
        .then((res) => {
            if (randomGroupTherapies.value.page == 1)
                randomGroupTherapies.value.data = []
            
            randomGroupTherapies.value.data = [
                ...randomGroupTherapies.value.data,
                ...res.data.data,
            ]

            updatePage(res, randomGroupTherapies)
        })
        .catch((err) => {
            console.error(err)
        })
        .finally(() => {
            clearGetting()
        })
}

function clearGetting() {
    getting.value.type = ''
    getting.value.show = false
}

function setGetting(type) {
    getting.value.type = type
    getting.value.show = true
}

function createPost(post) {
    const counsellorId = usePage().props.auth.user?.counsellor?.id

    posts.value.data = [
        {...post, 
            status: 'sending',
            addedbyId: counsellorId,
            addedbyType: 'Counsellor',
        },
        ...posts.value.data
    ]
}

function updatePost(post, idx) {
    posts.value.data.splice(idx, 1, post)
}

function deletePost(idx) {
    posts.value.data.splice(idx, 1)
}

function updatePostById(post) {
    posts.value.data.splice(posts.value.data.findIndex((p) => p.id == post.id), 1, post)
}

function deletePostById(post) {
    posts.value.data.splice(posts.value.data.findIndex((p) => p.id == post.id), 1)
}

function showPost() {
    showModal('post')
}

</script>

<template>
    <Head :title="t('home.title')" />

    <AuthenticatedLayout>
        <PaymentRequiredBanner
            v-if="paymentRequired"
            :message="paymentRequiredMessage"
            :payable-id="paymentRequiredPayableId"
            :payable-type="paymentRequiredPayableType"
            :simulated="paymentRequiredSimulated"
            :guardian-ask="paymentRequiredGuardianAsk"
        />

        <div class="pt-6 pb-12">
            <!-- SCRUM-528: a signed-out visitor is told what TalkTherapy is, under the page's one <h1>. -->
            <div v-if="!$page.props.auth.user" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <Card as="section" aria-labelledby="home-guest-heading">
                    <h1 id="home-guest-heading" class="text-2xl font-semibold text-gray-900">{{ t('guest.home.heading') }}</h1>
                    <p class="mt-2 max-w-2xl text-gray-700">{{ t('guest.home.intro') }}</p>
                </Card>
            </div>
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 my-4 flex justify-end">
                <HelpButton
                    :title="t('home.help')"
                    :page="PAGES.home"
                    class="mr-4"
                    :user="$page.props.auth?.user"
                />
            </div>
            <div 
                class="block space-y-4 relative lg:flex justify-start items-start lg:space-y-0 lg:space-x-0">
                <div class="w-full lg:w-[50%]">
                    <div id="home-counsellors-id" class="relative"></div>
                    <!-- SCRUM-476: the public showcase (guests see it too). Server-rendered, so no loader. -->
                    <div id="home-recognised-counsellors" class="max-w-7xl mx-auto sm:px-6 lg:px-8 mt-4">
                        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div class="p-6 text-gray-900">
                                <h2>{{ t('counsellors.home.recognised_title') }}</h2>
                                <p v-if="recognisedMonth" class="text-sm text-gray-600">{{ recognisedMonth }}</p>
                            </div>
                            <!-- One card for both counsellor sections (CounsellorCard), in the same scrolling row. -->
                            <div v-if="recognisedCounsellors?.length" :class="counsellorRow">
                                <CounsellorCard
                                    v-for="counsellor in recognisedCounsellors"
                                    :key="counsellor.id"
                                    :counsellor="counsellor"
                                    :class="counsellorCardWidth"
                                />
                            </div>
                            <div v-else class="text-center text-sm w-full mb-6 text-gray-600">{{ t('counsellors.home.recognised_empty') }}</div>
                        </div>
                    </div>

                    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 mt-4">
                        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <h2 class="p-6 text-gray-900">{{ t('counsellors.home.list_title') }}</h2>
                            <div v-if="loading" :class="counsellorRow">
                                <CounsellorCardLoader v-for="i in 3" :key="i" />
                            </div>
                            <div v-else-if="randomCounsellors.data?.length" :class="counsellorRow">
                                <CounsellorCard
                                    v-for="(counsellor) in randomCounsellors.data"
                                    :key="counsellor.id"
                                    :counsellor="counsellor"
                                    :class="counsellorCardWidth"
                                />
                            </div>
                            <div v-else-if="!getting.show && getting.type !== 'counsellors'" class="text-center text-sm w-full my-4 text-gray-600">{{ t('counsellors.home.list_empty') }}</div>
                            <div v-if="getting.show && getting.type == 'counsellors'" class="text-center text-sm w-full text-gray-600" role="status">{{ t('counsellors.home.list_loading_more') }}</div>
                            <button
                                v-if="randomCounsellors.page > 1 && !getting.show && getting.type !== 'counsellors'"
                                type="button"
                                class="block text-center text-sm w-fit mx-auto p-4 text-gray-600 hover:text-gray-900"
                                @click="getRandomCounsellors"
                            >{{ t('home.more') }}</button>
                        </div>
                    </div>
                    <!-- TODO show recent and random therapies -->
                    <div id="home-therapies-id" class="relative"></div>
                    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8" v-if="$page.props.auth.user">
                        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <h2 class="p-6 text-gray-900">{{ t('home.recent.title') }}</h2>
                            <div v-if="loading" class="m-2 px-4 pb-6 overflow-hidden overflow-x-auto space-x-5 flex justify-start items-center">
                                <TherapyCardLoader v-for="i in 3" :key="i" />
                            </div>
                            <div class="m-2 px-4 pb-6 overflow-hidden overflow-x-auto space-x-5 flex justify-start items-center" v-else-if="recentTherapies?.length">
                                <MiniTherapyComponent
                                    v-for="therapy in recentTherapies"
                                    :key="therapy.id"
                                    :therapy="therapy"
                                    class="w-[250px] shrink-0"
                                />
                            </div>
                            <div v-else class="px-6 pb-6 text-sm text-gray-600 space-y-3">
                                <p>{{ t('home.recent.empty') }}</p>
                                <CreateTherapyButton kind="individual" :label="t('home.recent.start')" />
                            </div>
                        </div>
                    </div>
                    
                    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 mt-4" v-if="$page.props.auth.user">
                        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <h2 class="p-6 text-gray-900">{{ t('home.recent_groups.title') }}</h2>
                            <div v-if="loading" class="m-2 px-4 pb-6 overflow-hidden overflow-x-auto space-x-5 flex justify-start items-center">
                                <TherapyCardLoader v-for="i in 3" :key="i" />
                            </div>
                            <div class="m-2 px-4 pb-6 overflow-hidden overflow-x-auto space-x-5 flex justify-start items-center" v-else-if="recentGroupTherapies?.length">
                                <MiniGroupTherapyComponent
                                    v-for="therapy in recentGroupTherapies"
                                    :key="therapy.id"
                                    :group-therapy="therapy"
                                    class="w-[250px] shrink-0"
                                />
                            </div>
                            <div v-else class="px-6 pb-6 text-sm text-gray-600 space-y-3">
                                <p>{{ t('home.recent_groups.empty') }}</p>
                                <div class="flex flex-wrap items-center gap-4">
                                    <a :href="route('public.therapies')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('home.recent_groups.browse') }}</a>
                                    <CreateTherapyButton kind="group" :label="t('home.recent_groups.start')" />
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 mt-8">
                        <div class="bg-white shadow-sm sm:rounded-lg">
                            <div class="p-6 text-gray-900 flex justify-between items-center">
                                <h2>{{ t('guest.home.sections.public_therapies') }}</h2>
                                <a :href="route('public.therapies')" class="text-blue-600 hover:text-blue-800 text-sm font-medium">{{ t('guest.home.sections.view_all') }}</a>
                            </div>
                            <div class="px-6 flex min-h-[100px] justify-start py-4 items-start overflow-hidden overflow-x-auto space-x-5">
                                <template v-if="loading">
                                    <TherapyCardLoader v-for="i in 3" :key="i" />
                                </template>
                                <template v-else-if="randomTherapies.data?.length">
                                    <MiniTherapyComponent
                                        v-for="therapy in randomTherapies.data"
                                        :key="therapy.id"
                                        :therapy="therapy"
                                        class="w-[250px] shrink-0"
                                    />
                                </template>
                                <div v-else-if="!getting.show && getting.type !== 'therapies'" class="text-sm w-full text-gray-600 space-y-3">
                                    <p>{{ t('home.public.empty') }}</p>
                                    <CreateTherapyButton v-if="$page.props.auth.user" kind="individual" :label="t('home.public.start')" />
                                    <a v-else :href="route('register')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('home.public.sign_up') }}</a>
                                </div>
                                <div v-if="getting.show && getting.type == 'therapies'" class="text-center text-sm w-full text-gray-600" role="status">{{ t('home.loading_more') }}</div>
                                <button
                                    v-if="randomTherapies.page > 1 && !getting.show && getting.type !== 'therapies'"
                                    type="button"
                                    class="shrink-0 text-center text-sm w-fit mx-auto p-4 text-gray-600 hover:text-gray-900"
                                    @click="getRandomTherapies"
                                >{{ t('home.more') }}</button>
                            </div>
                        </div>
                    </div>
                    
                    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 mt-4">
                        <div class="bg-white shadow-sm sm:rounded-lg">
                            <div class="p-6 text-gray-900 flex justify-between items-center">
                                <h2>{{ t('guest.home.sections.public_group_therapies') }}</h2>
                                <a :href="route('public.therapies')" class="text-blue-600 hover:text-blue-800 text-sm font-medium">{{ t('guest.home.sections.view_all') }}</a>
                            </div>
                            <div class="px-6 flex min-h-[100px] justify-start py-4 items-start overflow-hidden overflow-x-auto space-x-5">
                                <template v-if="loading">
                                    <TherapyCardLoader v-for="i in 3" :key="i" />
                                </template>
                                <template v-else-if="randomGroupTherapies.data?.length">
                                    <MiniGroupTherapyComponent
                                        v-for="therapy in randomGroupTherapies.data"
                                        :key="therapy.id"
                                        :group-therapy="therapy"
                                        class="w-[250px] shrink-0"
                                        @joined="(event) => joinedGroup(therapy, event)"
                                    />
                                </template>
                                <div v-else-if="!getting.show && getting.type !== 'group-therapies'" class="text-sm w-full text-gray-600 space-y-3">
                                    <p>{{ t('home.public.groups_empty') }}</p>
                                    <CreateTherapyButton v-if="$page.props.auth.user" kind="group" :label="t('home.public.start_group')" />
                                    <a v-else :href="route('register')" class="font-medium text-blue-700 hover:text-blue-900 underline">{{ t('home.public.sign_up') }}</a>
                                </div>
                                <div v-if="getting.show && getting.type == 'group-therapies'" class="text-center text-sm w-full text-gray-600" role="status">{{ t('home.loading_more') }}</div>
                                <button
                                    v-if="randomGroupTherapies.page > 1 && !getting.show && getting.type !== 'group-therapies'"
                                    type="button"
                                    class="shrink-0 text-center text-sm w-fit mx-auto p-4 text-gray-600 hover:text-gray-900"
                                    @click="getRandomGroupTherapies"
                                >{{ t('home.more') }}</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div
                    class="w-full mx-auto relative md:w-[70%] lg:w-[50%] shrink-0"
                >
                    <div id="home-posts-id" class="relative"></div>
                    <div class="mx-auto sm:px-6 lg:px-8 mt-4">
                        <div class="bg-white w-full shadow-sm sm:rounded-lg">
                            <div class="p-6 text-gray-900 flex justify-between items-center">
                                <h2>{{ t('guest.home.sections.posts') }}</h2>
                                <PrimaryButton
                                    v-if="computedCanCreatePost"
                                    @click="() => showModal('create post')">{{ t('home.posts.create') }}</PrimaryButton>
                            </div>
                            <div v-if="loading" class="p-2 space-y-4 w-full">
                                <PostCardLoader v-for="i in 3" :key="i" />
                            </div>
                            <div v-else-if="posts.data?.length" class="p-2 space-y-4 w-full">
                                <PostComponent
                                    v-for="(post, idx) in posts.data"
                                    :key="post.id"
                                    :position="idx + 1"
                                    :post="post"
                                    @created="(post) => updatePost(post, idx)"
                                    @updated="(post) => updatePost(post, idx)"
                                    @deleted="() => deletePost(idx)"
                                    class="w-full max-w-sm sm:max-w-full sm:w-[350px] md:w-96 lg:w-[400px] xl:w-[450px] mx-auto mb-8"
                                />
                            </div>
                            <div v-else class="text-sm text-gray-600 w-full h-[200px] flex flex-col gap-3 justify-center items-center">
                                <p>{{ t('home.posts.empty') }}</p>
                                <PrimaryButton v-if="computedCanCreatePost" @click="() => showModal('create post')">{{ t('home.posts.write_first') }}</PrimaryButton>
                            </div>
                            <div
                                v-if="getting.show && getting.type == 'posts'"
                                class="my-4 p-2 text-center text-sm text-gray-600"
                                role="status"
                            >{{ t('home.posts.loading') }}</div>
                            <button
                                v-if="posts.data?.length && posts.page && getting.type !== 'posts'"
                                type="button"
                                @click="getPosts"
                                class="block text-sm p-2 mb-4 w-fit mx-auto text-gray-600 hover:text-gray-900">{{ t('home.posts.more') }}</button>
                            <div
                                v-if="posts.data?.length && !posts.page"
                                class="text-sm w-full my-4 text-center text-gray-600">{{ t('home.posts.no_more') }}</div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </AuthenticatedLayout>

    <PostModal
        :show="modalData.show && modalData.type == 'post'"
        @close="closeModal"
        :post="post?.data ? post.data : post"
        @updated="updatePostById"
        @deleted="deletePostById"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />

    <PostFormModal
        mode="create"
        :show="modalData.show && modalData.type == 'create post'"
        @close="closeModal"
        @saved="createPost"
    />
</template>

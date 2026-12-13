<template>
    <section aria-labelledby="guardianship-title">
        <header>
            <h2 id="guardianship-title" class="text-lg font-medium text-gray-900">{{ t('profile.guardianship.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ t('profile.guardianship.intro') }}
            </p>
        </header>

        <p v-if="loading" class="mt-4 text-sm text-gray-600" role="status">{{ t('profile.guardianship.loading') }}</p>
        <div v-else-if="loadError" class="mt-4">
            <InputError role="alert" :message="loadError" />
            <SecondaryButton class="mt-2" type="button" @click="getGuardians">{{ t('profile.guardianship.try_again') }}</SecondaryButton>
        </div>

        <template v-else>
            <p class="mt-3 text-sm text-green-800" role="status">{{ status }}</p>

            <!-- Whoever has guardians sees them first; a minor never sees wards (only adults can be guardians). -->
            <div v-for="group in groups" :key="group.key" class="mt-4">
                <h3 :id="`guardianship-${group.key}`" tabindex="-1" class="text-sm font-semibold text-gray-900 focus:outline-none">
                    {{ group.title }}
                </h3>

                <ul v-if="group.rows.length" role="list" :aria-labelledby="`guardianship-${group.key}`" class="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                    <li v-for="row in group.rows" :key="row.id" class="flex flex-wrap items-center gap-3 p-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-sm font-semibold text-indigo-800" aria-hidden="true">
                            {{ initials(row.person) }}
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-gray-900 [overflow-wrap:anywhere]">
                                {{ row.person.deleted ? t('profile.guardianship.deleted_account') : (row.person.fullName || row.person.username) }}
                            </p>
                            <p class="text-xs text-gray-500 [overflow-wrap:anywhere]">
                                <template v-if="!row.person.deleted">@{{ row.person.username }} · </template>{{ group.key === 'wards' ? t('profile.guardianship.ward_since', { date: day(row.since) }) : t('profile.guardianship.guardian_since', { date: day(row.since) }) }}
                            </p>
                        </div>
                        <!-- SCRUM-534: a minor ward's payments, read-only (the page itself decides who may see them). -->
                        <Link
                            v-if="group.key === 'wards' && row.paymentsVisible && !row.person.deleted"
                            :href="route('guardian.wards.payments', { ward: row.person.id })"
                            class="inline-flex min-h-[44px] items-center rounded-md border border-gray-300 bg-white px-4 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                            :aria-label="t('payments.links.ward_label', { name: name(row.person) })"
                        >{{ t('payments.links.ward') }}</Link>
                        <SecondaryButton
                            v-if="group.key === 'wards'"
                            type="button"
                            class="min-h-[44px]"
                            :aria-label="t('profile.guardianship.remove_label', { name: name(row.person) })"
                            @click="confirming = row"
                        >{{ t('profile.guardianship.remove') }}</SecondaryButton>
                    </li>
                </ul>

                <p v-else class="mt-2 text-sm text-gray-600">{{ group.empty }}</p>
                <p v-if="group.key === 'guardians' && group.rows.length" class="mt-2 text-xs text-gray-500">
                    {{ t('profile.guardianship.guardian_only') }}
                </p>
            </div>

            <!-- SCRUM-441 (the user's decision): guardians are for under-18s only. -->
            <div v-if="!isAdult" class="mt-6 flex flex-wrap items-center gap-3">
                <PrimaryButton type="button" @click="() => showModal('add')">{{ t('profile.guardianship.add') }}</PrimaryButton>
                <p class="text-xs text-gray-500">{{ t('profile.guardianship.add_hint') }}</p>
            </div>
        </template>

        <!-- Removing a ward: who, and what follows. -->
        <MiniModal :show="!!confirming" :title="t('profile.guardianship.confirm_title', { name: confirming ? name(confirming.person) : '' })" @close="closeConfirm">
            <div class="p-6">
                <p class="mt-2 text-sm text-gray-700">
                    {{ t('profile.guardianship.confirm_body') }}
                </p>
                <InputError class="mt-2" role="alert" :message="removeError" />
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" :disabled="removing" @click="closeConfirm">{{ t('profile.common.cancel') }}</SecondaryButton>
                    <DangerButton type="button" :disabled="removing" @click="remove">{{ removing ? t('profile.guardianship.removing') : t('profile.guardianship.remove') }}</DangerButton>
                </div>
            </div>
        </MiniModal>

        <AddGuardianModal
            :show="modalData.show && modalData.type == 'add'"
            @close="closeModal"
        />
    </section>
</template>

<script setup>
// SCRUM-439 (the user's TODO): guardians and wards as plain lists in the profile card -- who, since when, and what can
// be done. Only a guardian (or the team) ends a guardianship (EnsureCanUpdateGuardianshipAction), and the ward is told.
// Whether a guardianship is paused isn't shown (the user's decision: it could reveal a guardian's suspension).
import useAuth from '@/Composables/useAuth';
import { computed, nextTick, onBeforeMount, ref } from 'vue';
import useModal from '@/Composables/useModal';
import AddGuardianModal from './AddGuardianModal.vue';
import PrimaryButton from './PrimaryButton.vue';
import SecondaryButton from './SecondaryButton.vue';
import DangerButton from './DangerButton.vue';
import InputError from './InputError.vue';
import MiniModal from './MiniModal.vue';
import { Link, usePage } from '@inertiajs/vue3';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
const { modalData, showModal, closeModal } = useModal()

const isAdult = computed(() => usePage().props.auth.user?.isAdult !== false)

const loading = ref(true)
const loadError = ref('')
const status = ref('')
const guardianship = ref([])

onBeforeMount(getGuardians)

const wards = computed(() => guardianship.value.filter((g) => g.isWard).map((g) => ({ id: g.id, person: g.ward ?? {}, since: g.since, paymentsVisible: !!g.paymentsVisible })))
const guardians = computed(() => guardianship.value.filter((g) => !g.isWard).map((g) => ({ id: g.id, person: g.guardian ?? {}, since: g.since })))

const groups = computed(() => {
    const guardianGroup = {
        key: 'guardians',
        title: t('profile.guardianship.guardians_title'),
        rows: guardians.value,
        empty: isAdult.value
            ? t('profile.guardianship.guardians_empty')
            : t('profile.guardianship.guardians_empty_minor'),
    }
    const wardGroup = {
        key: 'wards',
        title: t('profile.guardianship.wards_title'),
        rows: wards.value,
        empty: t('profile.guardianship.wards_empty'),
    }

    if (!isAdult.value) return [guardianGroup]

    return guardians.value.length ? [guardianGroup, wardGroup] : [wardGroup]
})

async function getGuardians() {
    loading.value = true
    loadError.value = ''

    try {
        const res = await axios.get(route('api.users.guardianship'))
        guardianship.value = [...res.data.data]
    } catch (err) {
        goToLogin(err)
        loadError.value = err.response?.data?.message ?? t('profile.guardianship.load_failed')
    } finally {
        loading.value = false
    }
}

// --- removing a ward ---
const confirming = ref(null)
const removing = ref(false)
const removeError = ref('')

function closeConfirm() {
    if (removing.value) return
    confirming.value = null
    removeError.value = ''
}

async function remove() {
    removing.value = true
    removeError.value = ''
    try {
        await axios.delete(route('api.guardianship.delete', { guardianshipId: confirming.value.id }))
        const who = name(confirming.value.person)
        guardianship.value = guardianship.value.filter((g) => g.id !== confirming.value.id)
        confirming.value = null
        status.value = t('profile.guardianship.removed', { name: who })
        nextTick(() => document.getElementById('guardianship-wards')?.focus())
    } catch (err) {
        removeError.value = err.response?.data?.message ?? t('profile.guardianship.remove_failed')
    } finally {
        removing.value = false
    }
}

function name(person) {
    return person?.deleted ? t('profile.guardianship.a_deleted_account') : (person?.fullName || `@${person?.username}`)
}

function initials(person) {
    if (person?.deleted) return '?'
    const parts = (person?.fullName || person?.username || '?').trim().split(/\s+/)
    return parts.slice(0, 2).map((p) => p[0]?.toUpperCase() ?? '').join('')
}

const { formatDate } = useFormat()

function day(value) {
    return value ? formatDate(`${value}T00:00:00Z`, { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }) : ''
}
</script>

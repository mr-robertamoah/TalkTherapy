<script setup>
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import CreateOrganizationForm from './CreateOrganizationForm.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    initialAdministeredOrganizations: {
        type: Object,
        required: true,
    },
})

const organizations = ref([...props.initialAdministeredOrganizations.data])
const nextPageUrl = ref(props.initialAdministeredOrganizations.links?.next ?? null)
const loadingMore = ref(false)
// SCRUM-519: any signed-in person can create an organisation (and becomes its owner).
const showCreate = ref(false)

async function loadMore() {
    if (!nextPageUrl.value) return

    loadingMore.value = true
    await axios.get(nextPageUrl.value)
        .then((res) => {
            organizations.value = [...organizations.value, ...res.data.data]
            nextPageUrl.value = res.data.links?.next ?? null
        })
        .finally(() => {
            loadingMore.value = false
        })
}
</script>

<template>
    <PageSection :title="t('organizations.mine.administered_title')">
        <template #actions>
            <PrimaryButton @click="() => showCreate = true">{{ t('organizations.create.open') }}</PrimaryButton>
        </template>

        <div v-if="!organizations.length" class="text-center py-8 text-gray-500">{{ t('organizations.mine.administered_empty') }}</div>

        <div v-else class="space-y-3">
            <div v-for="organization in organizations" :key="organization.id" class="border border-gray-200 rounded-lg p-4 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="text-sm font-semibold text-gray-900">{{ organization.name }}</div>
                    <div class="flex items-center gap-2 mt-1">
                        <span class="text-xs font-semibold px-2 py-1 rounded-full" :class="organization.isVerified ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-700'">
                            {{ organization.isVerified ? t('organizations.verification.verified') : t('organizations.verification.pending') }}
                        </span>
                        <span class="text-xs font-semibold px-2 py-1 rounded-full" :class="organization.role === 'OWNER' ? 'bg-purple-100 text-purple-700' : 'bg-blue-100 text-blue-700'">
                            {{ organization.role === 'OWNER' ? t('organizations.mine.role_owner') : t('organizations.mine.role_admin') }}
                        </span>
                    </div>
                </div>
                <Link
                    :href="route('organizations.dashboard', { organizationId: organization.id })"
                    class="disabled:bg-gray-600 inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150"
                >{{ t('organizations.mine.open_dashboard') }}</Link>
            </div>

            <div v-if="nextPageUrl" class="text-center mt-4">
                <button type="button" @click="loadMore" :disabled="loadingMore" class="min-h-[44px] px-2 text-sm text-blue-600 hover:underline">
                    {{ loadingMore ? t('organizations.loading') : t('organizations.mine.load_more') }}
                </button>
            </div>
        </div>
    </PageSection>

    <CreateOrganizationForm :show="showCreate" @close="() => showCreate = false" />
</template>

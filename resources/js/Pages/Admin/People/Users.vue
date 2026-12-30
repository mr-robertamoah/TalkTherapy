<script setup>
// SCRUM-387: the old /administrator "users" tab as its own page (SCRUM-430: a table). SCRUM-555: the list is paged and
// filtered on the page itself -- 20 a page, the page, search and filters in the URL (page, search, role, verified,
// suspended, minor; AdminListFilters), no longer over the admin.users API.
// SCRUM-574 (SCRUM-573): a super administrator can create an adult's account here ("Create user"); they're emailed an
// invite to set their own password.
import { computed, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminUsersComponent from '@/Components/AdminUsersComponent.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminCreateUserModal from '@/Components/Admin/AdminCreateUserModal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'

defineOptions({ layout: AdminLayout })

defineProps({
    users: { type: Object, required: true },
    inviteExpiryDays: { type: Number, default: 0 },
})

const optionLabels = { role: 'Role', verified: 'Email', suspended: 'Account', minor: 'Age' }

const isSuperAdmin = computed(() => !!usePage().props.auth.user?.isSuperAdmin)
const creating = ref(false)
// The list owns the page's one alert (and reloads itself).
const list = ref(null)

function created(user) {
    creating.value = false
    list.value?.accountCreated(user)
}
</script>

<template>
    <Head title="Users" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <h1 class="text-2xl font-bold text-gray-900">Users</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p class="mt-2 text-sm text-gray-600">Every account apart from your own, newest first. Edit someone's details or close their account.</p>
            </div>
            <PrimaryButton v-if="isSuperAdmin" type="button" class="shrink-0" @click="creating = true">Create user</PrimaryButton>
        </div>

        <AdminFilterBar
            prop="users"
            :list="users"
            options-as="select"
            :option-labels="optionLabels"
            search-label="Search by name, username or email"
            label="User filters"
        />

        <AdminUsersComponent ref="list" :users="users" class="w-full" />
    </div>

    <AdminCreateUserModal v-if="isSuperAdmin" :show="creating" :invite-days="inviteExpiryDays" @close="creating = false" @created="created" />
</template>

<script setup>
// SCRUM-387: the old /administrator "users" tab as its own page (SCRUM-430: a table). SCRUM-555: the list is paged and
// filtered on the page itself -- 20 a page, the page, search and filters in the URL (page, search, role, verified,
// suspended, minor; AdminListFilters), no longer over the admin.users API.
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AdminUsersComponent from '@/Components/AdminUsersComponent.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'

defineOptions({ layout: AdminLayout })

defineProps({
    users: { type: Object, required: true },
})

const optionLabels = { role: 'Role', verified: 'Email', suspended: 'Account', minor: 'Age' }
</script>

<template>
    <Head title="Users" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Users</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">Every account apart from your own, newest first. Edit someone's details or close their account.</p>
        </div>

        <AdminFilterBar
            prop="users"
            :list="users"
            options-as="select"
            :option-labels="optionLabels"
            search-label="Search by name, username or email"
            label="User filters"
        />

        <AdminUsersComponent :users="users" class="w-full" />
    </div>
</template>

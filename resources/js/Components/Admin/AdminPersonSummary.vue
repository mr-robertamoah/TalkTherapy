<script setup>
// SCRUM-575: one person as AdminPersonPicker.vue shows them (a result row and the chosen person) -- name,
// @username, a role chip and an age chip. Never a date of birth or email: the picker's endpoint sends neither.
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'

defineProps({
    // { name, username, role, age_band } from admin.account_setup.people
    person: { type: Object, required: true },
})

const roles = {
    admin: { label: 'Admin', tone: 'indigo' },
    counsellor: { label: 'Counsellor', tone: 'blue' },
    guardian: { label: 'Guardian', tone: 'green' },
    user: { label: 'User', tone: 'gray' },
}

const ages = {
    adult: { label: 'Adult', tone: 'gray' },
    minor: { label: 'Under 18', tone: 'amber' },
    no_dob: { label: 'No date of birth', tone: 'red' },
}

const roleChip = (person) => roles[person.role] ?? roles.user
const ageChip = (person) => ages[person.age_band] ?? ages.no_dob
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        <span class="min-w-0 break-words font-medium text-gray-900">{{ person.name }}</span>
        <span v-if="person.username" class="min-w-0 break-all text-gray-500">@{{ person.username }}</span>
        <span class="flex gap-1">
            <AdminStatusPill :label="roleChip(person).label" :tone="roleChip(person).tone" />
            <AdminStatusPill :label="ageChip(person).label" :tone="ageChip(person).tone" />
        </span>
    </div>
</template>

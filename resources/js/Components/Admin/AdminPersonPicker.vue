<script setup>
// SCRUM-575 (SCRUM-573 M2): pick a person for a super administrator's account setup form (make counsellor,
// link guardian). Searches admin.account_setup.people -- 2+ characters, at most 10 matches, never the date of
// birth or email -- and shows each match with AdminPersonSummary.vue (name, @username, role and age chips).
// v-model is the chosen person ({ id, name, username, role, age_band }) or null. `select` is emitted with the
// person when one is picked, and with null when the admin clicks "change" to pick again.
import { computed } from 'vue'
import SearchSelect from '@/Components/SearchSelect.vue'
import AdminPersonSummary from '@/Components/Admin/AdminPersonSummary.vue'

const props = defineProps({
    id: { type: String, default: undefined },
    // any | adult | minor | counsellor_candidate | guardian_candidate (SearchPeopleForSetupAction::ROLES)
    role: { type: String, default: 'any' },
    placeholder: { type: String, default: 'Search by name, username or email' },
    disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['select'])

const person = defineModel({ default: null })

const selected = computed({
    get: () => person.value,
    set: (value) => {
        person.value = value
        emit('select', value)
    },
})

const searchParams = computed(() => ({ role: props.role }))
</script>

<template>
    <SearchSelect
        :id="id"
        v-model="selected"
        search-route="admin.account_setup.people"
        search-param="search"
        :search-params="searchParams"
        :min-length="2"
        :placeholder="placeholder"
        :disabled="disabled"
        :get-label="(item) => item.name"
        :get-sub-label="(item) => item.username ? `@${item.username}` : null"
    >
        <template #item="{ item }">
            <AdminPersonSummary :person="item" class="py-1" />
        </template>
        <template #selected="{ item }">
            <AdminPersonSummary :person="item" />
        </template>
    </SearchSelect>
</template>

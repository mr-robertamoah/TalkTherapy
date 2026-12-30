<script setup>
// SCRUM-576 (SCRUM-573): the fields for a new adult's account in the super administrator's account setup forms
// ("Create user", and "Add counsellor"'s new person) -- first and last name, email (the invite goes there), date of
// birth (18 or over), an optional username and country. v-model is the form object; `errors` the server's field
// errors by name; `idPrefix` keeps the ids unique on the page. SCRUM-577: `adult` false (a child in "Link guardian")
// leaves out the date of birth and country -- the child's date of birth is asked for on its own.
import { computed } from 'vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import TextInput from '@/Components/TextInput.vue'
import CountrySelect from '@/Components/CountrySelect.vue'

defineProps({
    errors: { type: Object, default: () => ({}) },
    idPrefix: { type: String, required: true },
    adult: { type: Boolean, default: true },
})

const form = defineModel({ type: Object, required: true })

// The latest date of birth an adult can have (today, 18 years ago) -- the date picker's limit; the server decides.
const latestDob = computed(() => {
    const today = new Date()
    const limit = new Date(today.getFullYear() - 18, today.getMonth(), today.getDate())

    return `${limit.getFullYear()}-${String(limit.getMonth() + 1).padStart(2, '0')}-${String(limit.getDate()).padStart(2, '0')}`
})
</script>

<template>
    <div class="space-y-4">
        <div>
            <InputLabel :for="`${idPrefix}_first_name`" value="First name" />
            <TextInput :id="`${idPrefix}_first_name`" v-model="form.firstName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
            <InputError class="mt-2" :message="errors.firstName" />
        </div>

        <div>
            <InputLabel :for="`${idPrefix}_last_name`" value="Last name" />
            <TextInput :id="`${idPrefix}_last_name`" v-model="form.lastName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
            <InputError class="mt-2" :message="errors.lastName" />
        </div>

        <div>
            <InputLabel :for="`${idPrefix}_email`" value="Email" />
            <TextInput :id="`${idPrefix}_email`" v-model="form.email" type="email" class="mt-1 block w-full" autocomplete="off" maxlength="255" required :aria-describedby="`${idPrefix}_email_hint`" />
            <p :id="`${idPrefix}_email_hint`" class="mt-1 text-xs text-gray-500">The invite goes here -- check it carefully.</p>
            <InputError class="mt-2" :message="errors.email" />
        </div>

        <div v-if="adult">
            <InputLabel :for="`${idPrefix}_dob`" value="Date of birth" />
            <TextInput :id="`${idPrefix}_dob`" v-model="form.dob" type="date" class="mt-1 block w-full" :max="latestDob" required />
            <InputError class="mt-2" :message="errors.dob" />
        </div>

        <div>
            <InputLabel :for="`${idPrefix}_username`" value="Username (optional)" />
            <TextInput :id="`${idPrefix}_username`" v-model="form.username" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" :aria-describedby="`${idPrefix}_username_hint`" />
            <p :id="`${idPrefix}_username_hint`" class="mt-1 text-xs text-gray-500">Letters, numbers, - and _. Leave it empty and we'll make one from their name.</p>
            <InputError class="mt-2" :message="errors.username" />
        </div>

        <div v-if="adult">
            <InputLabel :for="`${idPrefix}_country`" value="Country (optional)" />
            <CountrySelect v-model="form.country" :input-id="`${idPrefix}_country`" class="mt-1 block w-full" />
            <InputError class="mt-2" :message="errors.country" />
        </div>
    </div>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import useContactSupport from '@/Composables/useContactSupport'
import { t } from '@/Support/i18n'

// SCRUM-583 (SCRUM-560 M5): "Contact support", to the /support form -- shown beside a refusal whose code is
// `contact_support` (the caller decides: v-if="asksToContactSupport(code)"). The link says which therapy or group page
// the person is on (useContactSupport().forPage()), never anything from the error. `inverse`: white, for a dark box.
defineProps({
    inverse: { type: Boolean, default: false },
})

const { forPage } = useContactSupport()
</script>

<template>
    <Link
        :href="forPage()"
        class="font-semibold underline rounded focus:outline-none focus:ring-2"
        :class="inverse ? 'text-white focus:ring-white' : 'text-indigo-700 hover:text-indigo-900 focus:ring-indigo-500'"
    >{{ t('layout.contact.support_link') }}</Link>
</template>

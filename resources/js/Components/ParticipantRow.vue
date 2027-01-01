<script setup>
// SCRUM-606: one person on a therapy or group page's Participants section -- a compact row (avatar, name, username),
// two to a row from sm in the parent's grid, instead of a large card or a grey slab. Someone shown without an id
// ("Member" to an outsider, SCRUM-602, or anonymous) gets a plain avatar and no username. A counsellor may link to
// their page (`href`); their verification badge goes in the default slot.
import { Link } from '@inertiajs/vue3'
import Avatar from '@/Components/Avatar.vue'

defineProps({
    name: { type: String, default: '' },
    username: { type: String, default: '' },
    avatar: { type: String, default: '' },
    href: { type: String, default: '' },
})
</script>

<template>
    <div class="flex min-w-0 items-center gap-3 rounded-md border border-gray-200 bg-white px-3 py-2">
        <Avatar class="shrink-0" avatar-text="" :size="40" :src="avatar || ''" />
        <div class="min-w-0 flex-1">
            <component
                :is="href ? Link : 'span'"
                :href="href || undefined"
                class="block truncate text-sm font-medium capitalize text-gray-900"
                :class="{ 'underline hover:text-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded': href }"
            >{{ name }}</component>
            <span v-if="username" class="block truncate text-xs text-gray-500">@{{ username }}</span>
            <slot />
        </div>
    </div>
</template>

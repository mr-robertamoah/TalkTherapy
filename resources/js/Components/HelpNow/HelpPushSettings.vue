<script setup>
// SCRUM-399: "Alert this device when I'm available" -- web push for urgent help rings, per device. Shown on the
// counsellor dashboard's urgent help card when it's switched on for the platform.
import { computed, onMounted } from 'vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import useWebPush, { needsHomeScreen, pushSupported } from '@/Composables/useWebPush'
import LocalizedText from '@/Components/LocalizedText.vue'

const { info, thisDeviceOn, busy, error, load, enable, disable, removeDevice } = useWebPush()

const supported = pushSupported()
const homeScreen = needsHomeScreen()
const otherDevices = computed(() => info.value.devices.filter((device) => !device.current))

function when(value) {
    return value ? new Date(value).toLocaleDateString() : null
}

onMounted(load)
</script>

<template>
    <div v-if="info.enabled" class="mt-4 border-t border-gray-100 pt-4 space-y-3" role="region" aria-labelledby="help-push-title">
        <LocalizedText as="h4" id="help-push-title" class="text-sm font-semibold text-gray-900" k="safety.push.title" />
        <LocalizedText as="p" class="text-sm text-gray-600" k="safety.push.intro" />

        <LocalizedText v-if="homeScreen" as="p" class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-800" k="safety.push.home_screen" />
        <LocalizedText v-else-if="!supported" as="p" class="text-sm text-gray-600" k="safety.push.unsupported" />
        <div v-else class="flex flex-wrap items-center gap-2">
            <PrimaryButton v-if="!thisDeviceOn" type="button" :disabled="busy" @click="enable"><LocalizedText v-if="busy" k="safety.push.turning_on" /><LocalizedText v-else k="safety.push.enable" /></PrimaryButton>
            <template v-else>
                <LocalizedText class="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-xs font-medium text-green-800" k="safety.push.enabled" />
                <SecondaryButton type="button" :disabled="busy" @click="disable"><LocalizedText k="safety.push.disable" /></SecondaryButton>
            </template>
        </div>
        <p v-if="error" class="text-sm text-red-700" role="alert">{{ error }}</p>

        <div v-if="otherDevices.length">
            <LocalizedText as="p" class="text-sm font-medium text-gray-800" k="safety.push.other_devices" />
            <ul class="mt-1 divide-y divide-gray-100 rounded-md border border-gray-200">
                <li v-for="device in otherDevices" :key="device.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                    <span class="text-gray-800">{{ device.label }} <span class="text-gray-500">· <LocalizedText k="safety.push.added" :replacements="{ date: when(device.addedAt) ?? '' }" /><template v-if="device.lastUsedAt"> · <LocalizedText k="safety.push.last_alerted" :replacements="{ date: when(device.lastUsedAt) }" /></template></span></span>
                    <button type="button" class="text-sm text-gray-600 underline hover:text-gray-900" @click="removeDevice(device.id)"><LocalizedText k="safety.push.remove" /></button>
                </li>
            </ul>
        </div>
    </div>
</template>

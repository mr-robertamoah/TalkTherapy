<script setup>
// SCRUM-34: two-factor sign-in on the profile -- turn it on (password, scan the QR, type a code, keep the recovery
// codes), make new recovery codes or turn it off (each: password and a code). Recovery codes are shown once, here.
import { computed, nextTick, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import DangerButton from '@/Components/DangerButton.vue'
import TextInput from '@/Components/TextInput.vue'
import SetPasswordPointer from '@/Components/SetPasswordPointer.vue'
import usePasswordSet from '@/Composables/usePasswordSet'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

const page = usePage()
const enabled = computed(() => !!page.props.auth?.user?.twoFactorEnabled)
const passwordSet = usePasswordSet()
// SCRUM-424: a reset the team scheduled, still waiting to apply.
const resetDueAt = computed(() => page.props.auth?.user?.twoFactorResetDueAt)
const { formatDateTime } = useFormat()
const cancellingReset = ref(false)
const resetError = ref('')

async function cancelReset() {
    if (cancellingReset.value) return
    cancellingReset.value = true
    resetError.value = ''
    try {
        await axios.delete(route('two_factor.reset.cancel'))
        router.reload({ only: ['auth'] })
    } catch (error) {
        resetError.value = error?.response?.data?.message || t('profile.common.something_wrong')
    } finally {
        cancellingReset.value = false
    }
}

// idle | password (for: setup, codes, disable) | scan | codes
const step = ref('idle')
const purpose = ref(null)
const busy = ref(false)
const password = ref('')
const code = ref('')
const errors = ref({})
const setup = ref(null) // { secret, qrSvg }
const recoveryCodes = ref([])
const copied = ref(false)
const passwordInput = ref(null)
const codeInput = ref(null)

function reset() {
    step.value = 'idle'
    purpose.value = null
    password.value = ''
    code.value = ''
    errors.value = {}
    setup.value = null
    copied.value = false
}

function ask(forWhat) {
    reset()
    purpose.value = forWhat
    step.value = 'password'
    nextTick(() => passwordInput.value?.focus())
}

function failed(error) {
    const data = error?.response?.data ?? {}
    const fieldErrors = Object.fromEntries(Object.entries(data.errors ?? {}).map(([key, value]) => [key, Array.isArray(value) ? value[0] : value]))
    errors.value = Object.keys(fieldErrors).length ? fieldErrors : { alert: data.message || t('profile.common.something_wrong') }
}

async function submitPassword() {
    if (busy.value) return
    busy.value = true
    errors.value = {}
    try {
        if (purpose.value === 'setup') {
            const { data } = await axios.post(route('two_factor.setup'), { current_password: password.value })
            setup.value = data
            step.value = 'scan'
            nextTick(() => codeInput.value?.focus())
        } else if (purpose.value === 'codes') {
            const { data } = await axios.post(route('two_factor.recovery_codes'), { current_password: password.value, code: code.value })
            showCodes(data.recoveryCodes)
        } else {
            await axios.delete(route('two_factor.destroy'), { data: { current_password: password.value, code: code.value } })
            reset()
            router.reload({ only: ['auth'] })
        }
        password.value = ''
    } catch (error) {
        failed(error)
    } finally {
        busy.value = false
    }
}

async function confirm() {
    if (busy.value) return
    busy.value = true
    errors.value = {}
    try {
        const { data } = await axios.post(route('two_factor.confirm'), { code: code.value })
        setup.value = null
        showCodes(data.recoveryCodes)
        router.reload({ only: ['auth'] })
    } catch (error) {
        failed(error)
    } finally {
        busy.value = false
    }
}

function showCodes(codes) {
    recoveryCodes.value = codes
    code.value = ''
    step.value = 'codes'
}

async function copyCodes() {
    try {
        await navigator.clipboard.writeText(recoveryCodes.value.join('\n'))
        copied.value = true
    } catch {
        copied.value = false
    }
}

// The user's TODO: keep the codes as a file too. Made in the browser -- they never travel again.
function downloadCodes() {
    const text = [t('profile.two_factor.codes.file_title'), t('profile.two_factor.codes.file_note'), '', ...recoveryCodes.value, ''].join('\n')
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }))
    const link = Object.assign(document.createElement('a'), { href: url, download: 'talktherapy-recovery-codes.txt' })
    document.body.appendChild(link)
    link.click()
    link.remove()
    // Later, not at once: some browsers abort a download whose address is revoked straight away.
    setTimeout(() => URL.revokeObjectURL(url), 1000)
}

function doneWithCodes() {
    recoveryCodes.value = []
    reset()
}

// The server-drawn SVG as an image, not inserted as HTML (security review: no markup sink).
const qrSrc = computed(() => (setup.value?.qrSvg ? `data:image/svg+xml;base64,${btoa(setup.value.qrSvg)}` : ''))

const passwordTitle = computed(() => ({
    setup: () => t('profile.two_factor.confirm.setup'),
    codes: () => t('profile.two_factor.confirm.codes'),
    disable: () => t('profile.two_factor.confirm.disable'),
}[purpose.value]?.() ?? ''))
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.two_factor.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ t('profile.two_factor.intro') }}
            </p>
            <p class="mt-3 text-sm">
                {{ t('profile.common.status') }}
                <span v-if="enabled" class="font-medium text-green-700">{{ t('profile.two_factor.on') }}</span>
                <span v-else class="font-medium text-gray-700">{{ t('profile.two_factor.off') }}</span>
            </p>
        </header>

        <!-- SCRUM-424: a reset the team scheduled. -->
        <div v-if="enabled && resetDueAt" role="status" class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            <p>
                <span class="font-medium">{{ t('profile.two_factor.reset.scheduled_lead') }}</span>
                {{ t('profile.two_factor.reset.scheduled_body', { date: formatDateTime(resetDueAt) }) }}
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <SecondaryButton type="button" :disabled="cancellingReset" @click="cancelReset">{{ t('profile.two_factor.reset.cancel') }}</SecondaryButton>
            </div>
            <InputError class="mt-2" :message="resetError" />
        </div>

        <!-- SCRUM-455: every step asks for the password, which an account made with Google may not have. -->
        <SetPasswordPointer v-if="!passwordSet" class="mt-6" :action="enabled ? t('profile.password_pointer.actions.change_two_factor') : t('profile.password_pointer.actions.turn_on_two_factor')" />

        <!-- Not started -->
        <div v-else-if="step === 'idle'" class="mt-6 flex flex-wrap gap-3">
            <PrimaryButton v-if="!enabled" @click="ask('setup')">{{ t('profile.two_factor.turn_on') }}</PrimaryButton>
            <template v-else>
                <SecondaryButton @click="ask('codes')">{{ t('profile.two_factor.new_codes') }}</SecondaryButton>
                <DangerButton @click="ask('disable')">{{ t('profile.two_factor.turn_off') }}</DangerButton>
            </template>
        </div>

        <!-- Password (and a code, to turn off) -->
        <form v-else-if="step === 'password'" class="mt-6 space-y-4" @submit.prevent="submitPassword">
            <p class="text-sm font-medium text-gray-800">{{ passwordTitle }}</p>
            <div>
                <InputLabel for="two_factor_password" :value="t('profile.common.your_password')" />
                <TextInput
                    id="two_factor_password"
                    ref="passwordInput"
                    v-model="password"
                    type="password"
                    class="mt-1 block w-full"
                    autocomplete="current-password"
                />
                <InputError class="mt-2" :message="errors.current_password" />
            </div>
            <div v-if="purpose !== 'setup'">
                <InputLabel for="two_factor_code" :value="t('profile.two_factor.code_label')" />
                <TextInput
                    id="two_factor_code"
                    v-model="code"
                    type="text"
                    class="mt-1 block w-full"
                    autocomplete="one-time-code"
                    maxlength="20"
                />
                <InputError class="mt-2" :message="errors.code" />
            </div>
            <InputError :message="errors.alert" />
            <div class="flex items-center gap-3">
                <PrimaryButton type="submit" :disabled="busy || !password || (purpose !== 'setup' && !code)">{{ t('profile.common.continue') }}</PrimaryButton>
                <SecondaryButton type="button" :disabled="busy" @click="reset">{{ t('profile.common.cancel') }}</SecondaryButton>
            </div>
        </form>

        <!-- Scan and confirm -->
        <form v-else-if="step === 'scan'" class="mt-6 space-y-4" @submit.prevent="confirm">
            <ol class="list-decimal space-y-1 pl-5 text-sm text-gray-700">
                <li>{{ t('profile.two_factor.scan.open_app') }}</li>
                <li>{{ t('profile.two_factor.scan.scan') }}</li>
                <li>{{ t('profile.two_factor.scan.enter') }}</li>
            </ol>
            <img :src="qrSrc" :alt="t('profile.two_factor.scan.qr_alt')" width="192" height="192" class="rounded-lg border border-gray-200 bg-white p-3" />
            <div>
                <p class="text-xs text-gray-600">{{ t('profile.two_factor.scan.key') }}</p>
                <code class="mt-1 block break-all rounded-md border border-gray-200 bg-gray-50 px-3 py-2 font-mono text-sm text-gray-900">{{ setup.secret }}</code>
            </div>
            <div>
                <InputLabel for="two_factor_confirm_code" :value="t('profile.two_factor.scan.code')" />
                <TextInput
                    id="two_factor_confirm_code"
                    ref="codeInput"
                    v-model="code"
                    type="text"
                    inputmode="numeric"
                    class="mt-1 block w-40"
                    autocomplete="one-time-code"
                    maxlength="7"
                />
                <InputError class="mt-2" :message="errors.code" />
            </div>
            <InputError :message="errors.alert" />
            <div class="flex items-center gap-3">
                <PrimaryButton type="submit" :disabled="busy || !code">{{ t('profile.two_factor.turn_on') }}</PrimaryButton>
                <SecondaryButton type="button" :disabled="busy" @click="reset">{{ t('profile.common.cancel') }}</SecondaryButton>
            </div>
        </form>

        <!-- Recovery codes, shown once -->
        <div v-else-if="step === 'codes'" class="mt-6 space-y-4">
            <div role="status" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                <span class="font-medium">{{ t('profile.two_factor.codes.save_lead') }}</span>
                {{ t('profile.two_factor.codes.save_body') }}
            </div>
            <ul class="grid grid-cols-2 gap-2 rounded-md border border-gray-200 bg-gray-50 p-4 font-mono text-sm text-gray-900">
                <li v-for="recoveryCode in recoveryCodes" :key="recoveryCode">{{ recoveryCode }}</li>
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <SecondaryButton type="button" @click="copyCodes">{{ t('profile.two_factor.codes.copy') }}</SecondaryButton>
                <SecondaryButton type="button" @click="downloadCodes">{{ t('profile.two_factor.codes.download') }}</SecondaryButton>
                <PrimaryButton type="button" @click="doneWithCodes">{{ t('profile.two_factor.codes.done') }}</PrimaryButton>
                <p v-if="copied" class="text-sm text-gray-600" role="status">{{ t('profile.two_factor.codes.copied') }}</p>
            </div>
        </div>
    </section>
</template>

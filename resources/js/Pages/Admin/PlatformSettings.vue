<script setup>
// SCRUM-527: the platform fee and the minimum payout per currency, on their own page (they were at the top of
// Payouts). The same routes save them (admin.settings.platform-fee.update / admin.settings.minimum-payout.update); only
// a super administrator may change them (UpdateSettingAction), so everyone else sees them read-only.
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import PageSection from '@/Components/PageSection.vue'
import Alert from '@/Components/Alert.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import TextInput from '@/Components/TextInput.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm, { inertiaAsPromise } from '@/Composables/useConfirm'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    settings: { type: Object, required: true },
    canEdit: { type: Boolean, default: false },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const feeForm = useForm({ percentage: props.settings.platformFeePercentage })
const amountsForm = useForm({
    amounts: props.settings.minimumPayoutAmounts.map((row) => ({ ...row })),
})

// SCRUM-513: the fee applies to every counsellor's next earnings, so it's confirmed first. A rejected value or a
// refusal shows in the dialog (and a rejected value under the field too).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function saveFee() {
    ask({
        title: 'Change the platform fee?',
        message: `From now on, ${feeForm.percentage}% is taken as the platform fee from every payment counsellors earn from. Earnings already recorded keep the fee they had.`,
        confirmLabel: 'save platform fee',
        variant: 'warning',
    }, () => inertiaAsPromise(feeForm, route('admin.settings.platform-fee.update'), {
        preserveScroll: true,
        errorKeys: ['percentage', 'alert'],
        onSuccess: () => setSuccessAlertData({ message: 'Platform fee updated.' }),
    }))
}

function saveMinimumAmounts() {
    amountsForm.post(route('admin.settings.minimum-payout.update'), {
        preserveScroll: true,
        onSuccess: () => setSuccessAlertData({ message: 'Minimum payouts updated.' }),
        onError: (errors) => {
            if (errors.alert) setFailedAlertData({ message: errors.alert })
        },
    })
}
</script>

<template>
    <Head title="Platform settings" />

    <div class="my-8 w-full max-w-3xl mx-auto space-y-6 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Platform settings</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">
                Used across every counsellor's earnings and payouts.
                <template v-if="!canEdit"> Only a super administrator can change them.</template>
            </p>
        </div>

        <PageSection title="Platform fee">
            <form class="space-y-2" @submit.prevent="saveFee">
                <InputLabel for="feePercentage" value="Platform fee (%)" />
                <p id="feePercentageHint" class="text-xs text-gray-500">Taken from every payment counsellors earn from, between 0 and 100.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <TextInput
                        id="feePercentage"
                        type="number"
                        min="0"
                        max="100"
                        step="0.01"
                        class="block w-full sm:w-48"
                        aria-describedby="feePercentageHint"
                        :disabled="!canEdit"
                        v-model="feeForm.percentage"
                    />
                    <PrimaryButton v-if="canEdit" :busy="feeForm.processing">save platform fee</PrimaryButton>
                </div>
                <InputError :message="feeForm.errors.percentage" />
            </form>
        </PageSection>

        <PageSection title="Minimum payouts">
            <form @submit.prevent="saveMinimumAmounts">
                <fieldset>
                    <legend class="text-sm text-gray-600">The smallest balance a counsellor can withdraw, per currency.</legend>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div v-for="(row, index) in amountsForm.amounts" :key="row.currency">
                            <InputLabel :for="`minimumPayout-${row.currency}`" :value="`Minimum payout (${row.currency})`" />
                            <TextInput
                                :id="`minimumPayout-${row.currency}`"
                                type="number"
                                min="0"
                                step="0.01"
                                class="mt-1 block w-full"
                                :disabled="!canEdit"
                                v-model="amountsForm.amounts[index].amount"
                            />
                            <InputError class="mt-1" :message="amountsForm.errors[`amounts.${index}.amount`]" />
                        </div>
                    </div>
                </fieldset>
                <InputError class="mt-2" :message="amountsForm.errors.amounts" />
                <div v-if="canEdit" class="flex justify-end mt-4">
                    <PrimaryButton :busy="amountsForm.processing">save minimum payouts</PrimaryButton>
                </div>
            </form>
        </PageSection>
    </div>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
</template>

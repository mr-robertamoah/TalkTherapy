<script setup>
import useAlert from "@/Composables/useAlert";
import useModal from "@/Composables/useModal";
import { useForm, usePage } from "@inertiajs/vue3";
import { computed, watch } from "vue";
import Alert from "./Alert.vue";
import FormLoader from "./FormLoader.vue";
import InputLabel from "./InputLabel.vue";
import TextInput from "./TextInput.vue";
import InputError from "./InputError.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Modal from "./Modal.vue";
import Select from "./Select.vue";
import { t } from "@/Support/i18n";

// TT-7.6d/SCRUM-228: mirrors UpdateCounsellorPricing.vue's structure -- a Modal wrapping a
// useForm() submit to a named route, with the standard onError/onBefore/onFinish alert/loading
// wiring already established across this codebase's other profile-edit modals.

const { modalData, closeModal } = useModal()
const { alertData, setAlertData, clearAlertData } = useAlert()

const emits = defineEmits(['closeModal'])
const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    payoutAccount: {
        default: null,
    },
})

const typeOptions = computed(() => [
    { name: t('counsellors.edit.payout_destination.bank_account'), value: 'NUBAN' },
    { name: t('counsellors.edit.payout_destination.mobile_money'), value: 'MOBILE_MONEY' },
])
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const currencyOptions = computed(() => supportedCurrencies.map(code => ({ name: code, value: code })))

const destinationForm = useForm({
    type: 'NUBAN',
    accountNumber: '',
    bankCode: '',
    currency: defaultCurrency,
})

watch(
    () => props.show,
    () => {
        modalData.value.show = props.show

        if (props.show) setUpdateData()
    }
)

function setUpdateData() {
    destinationForm.clearErrors()
    destinationForm.type = props.payoutAccount?.type ?? 'NUBAN'
    destinationForm.accountNumber = ''
    destinationForm.bankCode = ''
    destinationForm.currency = props.payoutAccount?.currency ?? defaultCurrency
}

const canSave = computed(() => {
    return !!destinationForm.type
        && !!destinationForm.accountNumber
        && !!destinationForm.bankCode
        && !!destinationForm.currency
})

function closeThisModal() {
    emits('closeModal')
    closeModal()
}

function saveDestination() {
    if (!canSave.value) {
        setAlertData({
            show: true,
            type: 'failed',
            message: t('counsellors.edit.payout_destination.required'),
        })
        return
    }

    destinationForm.post(route('payout.destination.store'), {
        onSuccess: () => {
            closeThisModal()
        },
        onError: (errors) => {
            if (errors.alert) {
                setAlertData({ show: true, type: 'failed', message: errors.alert })
            }
        },
    })
}
</script>

<template>
    <Modal
        :show="modalData.show"
        @close="closeThisModal"
    >
        <div class="p-4">
            <div class="w-full mt-2 mb-4">
                <div
                    class="w-fit mx-auto text-2xl font-bold bg-gradient-to-r from-gray-800 to-gray-500 bg-clip-text text-transparent mb-2"
                >{{ payoutAccount ? t('counsellors.edit.payout_destination.update_title') : t('counsellors.edit.payout_destination.set_up_title') }}</div>
                <hr>
            </div>

            <div class="text-sm text-gray-600 text-center mb-4">
                {{ t('counsellors.edit.payout_destination.intro') }}
            </div>

            <FormLoader class="top-14 mx-auto" :show="destinationForm.processing" :text="t('counsellors.edit.payout_destination.saving')"/>
            <div class="max-h-[80vh] overflow-hidden p-2 overflow-y-auto">
                <form @submit.prevent="saveDestination">
                    <div class="w-full mt-4 mx-auto max-w-[500px] bg-gray-200 sm:rounded-lg p-6">
                        <div class="mb-4">
                            <InputLabel for="destinationType" :value="t('counsellors.edit.payout_destination.type')" />
                            <Select
                                id="destinationType"
                                class="mt-1 block w-full"
                                v-model="destinationForm.type"
                                :options="typeOptions"
                                :default-option="t('counsellors.edit.payout_destination.type_placeholder')"
                            />
                            <InputError class="mt-2" :message="destinationForm.errors.type" />
                        </div>

                        <div class="mb-4">
                            <InputLabel for="bankCode" :value="destinationForm.type === 'MOBILE_MONEY' ? t('counsellors.edit.payout_destination.network_code') : t('counsellors.edit.payout_destination.bank_code')" />
                            <TextInput
                                id="bankCode"
                                type="text"
                                class="mt-1 block w-full"
                                v-model="destinationForm.bankCode"
                            />
                            <InputError class="mt-2" :message="destinationForm.errors.bankCode" />
                        </div>

                        <div class="mb-4">
                            <InputLabel for="accountNumber" :value="destinationForm.type === 'MOBILE_MONEY' ? t('counsellors.edit.payout_destination.mobile_money_number') : t('counsellors.edit.payout_destination.account_number')" />
                            <TextInput
                                id="accountNumber"
                                type="text"
                                class="mt-1 block w-full"
                                v-model="destinationForm.accountNumber"
                            />
                            <InputError class="mt-2" :message="destinationForm.errors.accountNumber" />
                        </div>

                        <div class="mb-2">
                            <InputLabel for="currency" :value="t('counsellors.edit.payout_destination.currency')" />
                            <Select
                                id="currency"
                                class="mt-1 block w-[40%] max-w-[120px]"
                                v-model="destinationForm.currency"
                                :options="currencyOptions"
                                :default-option="t('counsellors.edit.payout_destination.currency_placeholder')"
                            />
                            <InputError class="mt-2" :message="destinationForm.errors.currency" />
                        </div>
                    </div>

                    <div class="w-full flex items-center justify-end mt-4">
                        <PrimaryButton :class="{ 'opacity-25': destinationForm.processing }" :disabled="!canSave || destinationForm.processing">
                            {{ t('counsellors.edit.payout_destination.save') }}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </div>
    </Modal>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>

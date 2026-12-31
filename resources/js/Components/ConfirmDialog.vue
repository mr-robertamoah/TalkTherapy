<script setup>
// SCRUM-513: the one confirmation for a destructive (or otherwise weighty) action. A small Modal: a named title, one
// sentence saying what happens (`message`; the default slot adds details, e.g. the amount and where it goes), an
// optional or required reason, and Cancel (secondary) beside Confirm (danger by default -- `variant` primary or
// warning for an action that loses nothing). Escape, the backdrop and Cancel all emit `cancel`; Confirm emits
// `confirm` with the trimmed reason (null when there is none). The caller sends the request and sets `busy` while it
// runs (nothing closes then), and `error` to show why it failed. useConfirm() holds this state for you.
import { computed, ref, useId, watch } from 'vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import WarningButton from '@/Components/WarningButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import ContactSupportLink from '@/Components/ContactSupportLink.vue';
import { asksToContactSupport } from '@/Support/contactSupport';
import { t } from '@/Support/i18n';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    title: {
        type: String,
        required: true,
    },
    // One sentence: what happens, and what is lost.
    message: {
        type: String,
        default: '',
    },
    confirmLabel: {
        type: String,
        default: () => t('ui.confirm.confirm'),
    },
    cancelLabel: {
        type: String,
        default: () => t('ui.confirm.cancel'),
    },
    // danger (destructive -- the default) | warning | primary
    variant: {
        type: String,
        default: 'danger',
        validator: (value) => ['danger', 'warning', 'primary'].includes(value),
    },
    busy: {
        type: Boolean,
        default: false,
    },
    // none | optional | required
    reason: {
        type: String,
        default: 'none',
        validator: (value) => ['none', 'optional', 'required'].includes(value),
    },
    reasonLabel: {
        type: String,
        default: '',
    },
    reasonMax: {
        type: Number,
        default: 1000,
    },
    // Why the action failed (the dialog stays open so nothing typed is lost).
    error: {
        type: String,
        default: '',
    },
    // SCRUM-583: the error's code, when it has one -- `contact_support` adds a "Contact support" link under it.
    errorCode: {
        type: String,
        default: null,
    },
});

const emit = defineEmits(['confirm', 'cancel']);

const BUTTONS = { danger: DangerButton, warning: WarningButton, primary: PrimaryButton };
const confirmButton = computed(() => BUTTONS[props.variant] ?? DangerButton);

const fieldId = `confirm-reason-${useId()}`;
const reasonText = ref('');
const touched = ref(false);

// A fresh reason each time it opens.
watch(() => props.show, (open) => {
    if (open) {
        reasonText.value = '';
        touched.value = false;
    }
});

const asksReason = computed(() => props.reason !== 'none');
const missingReason = computed(() => props.reason === 'required' && !reasonText.value.trim());
// The hint while a required reason is missing, and the server's error -- both read with the field.
const describedBy = computed(() => [missingReason.value && `${fieldId}-hint`, props.error && `${fieldId}-error`].filter(Boolean).join(' ') || undefined);
const label = computed(() => props.reasonLabel || (props.reason === 'required' ? t('ui.confirm.reason') : t('ui.confirm.reason_optional')));

function cancel() {
    if (!props.busy) emit('cancel');
}

function confirm() {
    if (props.busy || missingReason.value) return;

    emit('confirm', asksReason.value ? (reasonText.value.trim() || null) : null);
}
</script>

<template>
    <Modal :show="show" size="sm" :title="title" :closeable="!busy" :close-button="false" padded @close="cancel">
        <p v-if="message" class="text-sm text-gray-700">{{ message }}</p>

        <slot />

        <div v-if="asksReason" class="mt-4">
            <InputLabel :for="fieldId" :value="label" />
            <TextBox
                :id="fieldId"
                v-model="reasonText"
                class="mt-1 block w-full"
                rows="3"
                :maxlength="reasonMax"
                :required="reason === 'required'"
                :aria-invalid="missingReason && touched ? 'true' : undefined"
                :aria-describedby="describedBy"
                :disabled="busy"
                autofocus
                @blur="touched = true"
            />
            <p
                v-if="missingReason"
                :id="`${fieldId}-hint`"
                class="mt-1 text-sm"
                :class="touched ? 'text-red-600' : 'text-gray-600'"
            >{{ t('ui.confirm.reason_required') }}</p>
        </div>

        <InputError :id="`${fieldId}-error`" class="mt-3" :message="error" role="alert" />
        <p v-if="error && asksToContactSupport(errorCode)" class="mt-1 text-sm"><ContactSupportLink /></p>

        <template #footer>
            <SecondaryButton :disabled="busy" @click="cancel">{{ cancelLabel }}</SecondaryButton>
            <component :is="confirmButton" type="button" :busy="busy" :disabled="missingReason" @click="confirm">{{ confirmLabel }}</component>
        </template>
    </Modal>
</template>

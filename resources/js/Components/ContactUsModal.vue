<script setup>
import { ref } from 'vue';
import Modal from '@/Components/Modal.vue';
import ContactForm from '@/Components/ContactForm.vue';
import { t } from '@/Support/i18n';

// SCRUM-580/583 (SCRUM-560 M2/M5): the "Contact us" dialog, in both layouts (the footer's "Contact us"). The form is the
// shared one (ContactForm) -- the /support page shows it too. Emptied when the dialog closes.
defineProps({
    show: {
        default: false,
        type: Boolean
    },
})

const emits = defineEmits(['closeModal', 'onSuccess'])

const form = ref(null)

function closeModal() {
    form.value?.reset()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        :title="t('layout.contact.title')"
        @close="closeModal"
    >
        <div class="p-4 sm:p-6">
            <ContactForm ref="form" id-prefix="contact-dialog" @sent="(contact) => emits('onSuccess', contact)" />
        </div>
    </Modal>
</template>

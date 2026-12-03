<script setup>
// The user's TODO (TT-12.2a): read as a plain list; Edit (bottom left) turns the card into the form. SCRUM-422: changing
// the email (adding, replacing or clearing it) asks for the current password, and the previous verified address is told.
import CardActions from '@/Components/CardActions.vue';
import CountrySelect from '@/Components/CountrySelect.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Select from '@/Components/Select.vue';
import TextInput from '@/Components/TextInput.vue';
import SetPasswordPointer from '@/Components/SetPasswordPointer.vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import { format, subYears } from 'date-fns';
import usePasswordSet from '@/Composables/usePasswordSet';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';

defineProps({
    dobChangePendingApproval: {
        type: Boolean,
        default: false,
    },
});

const page = usePage();
// Always the latest saved values (a one-off copy went stale after a save, and Cancel brought old edits back).
const user = computed(() => page.props.auth.user ?? {});
// SCRUM-455
const passwordSet = usePasswordSet();
const { formatDate, formatDateTime } = useFormat();

// A date of birth is a calendar day: read its YYYY-MM-DD as is. (new Date(...) on the server's value shifted it a day
// in timezones behind UTC.)
function dayOf(value) {
    const day = String(value ?? '').slice(0, 10);

    return /^\d{4}-\d{2}-\d{2}$/.test(day) ? day : '';
}

function showDay(day) {
    if (!day) return '';
    const [year, month, date] = day.split('-').map(Number);

    return formatDate(new Date(year, month - 1, date), { day: 'numeric', month: 'long', year: 'numeric' });
}

function savedValues() {
    return {
        firstName: user.value.firstName ?? '',
        lastName: user.value.lastName ?? '',
        otherNames: user.value.otherNames ?? '',
        email: user.value.email ?? '',
        dob: dayOf(user.value.dob),
        gender: user.value.gender ?? '',
        country: user.value.country ?? '',
        current_password: '',
    };
}

const form = useForm(savedValues());

const editing = ref(false);

// SCRUM-427
const pendingBusy = ref(false);
const pendingMessage = ref('');

async function resendPending() {
    if (pendingBusy.value) return;
    pendingBusy.value = true;
    pendingMessage.value = '';
    try {
        await axios.post(route('profile.email.resend'));
        pendingMessage.value = t('profile.info.pending.sent');
    } catch (error) {
        pendingMessage.value = error?.response?.status === 429 ? t('profile.info.pending.wait') : (error?.response?.data?.message || t('profile.common.something_wrong'));
    } finally {
        pendingBusy.value = false;
    }
}

async function cancelPending() {
    if (pendingBusy.value) return;
    pendingBusy.value = true;
    pendingMessage.value = '';
    try {
        await axios.delete(route('profile.email.cancel'));
        router.reload({ only: ['auth'] });
    } catch (error) {
        pendingMessage.value = error?.response?.data?.message || t('profile.common.something_wrong');
    } finally {
        pendingBusy.value = false;
    }
}
const saved = ref(false);
const editButton = ref(null);
const firstField = ref(null);

// Stored as GenderEnum values (MALE, FEMALE, NON_BINARY).
const GENDERS = {
    MALE: () => t('profile.info.genders.male'),
    FEMALE: () => t('profile.info.genders.female'),
    NON_BINARY: () => t('profile.info.genders.non_binary'),
};

const details = computed(() => [
    { key: 'firstName', label: t('profile.info.fields.first_name'), value: user.value.firstName },
    { key: 'lastName', label: t('profile.info.fields.last_name'), value: user.value.lastName },
    { key: 'otherNames', label: t('profile.info.fields.other_names'), value: user.value.otherNames },
    { key: 'email', label: t('profile.info.fields.email'), value: user.value.email, email: true },
    { key: 'dob', label: t('profile.info.fields.dob'), value: showDay(dayOf(user.value.dob)) },
    { key: 'gender', label: t('profile.info.fields.gender'), value: GENDERS[String(user.value.gender ?? '').toUpperCase()]?.() ?? user.value.gender },
    { key: 'country', label: t('profile.info.fields.country'), value: user.value.country },
]);

// The gender picker's choices, from the same lines as the details list (the Select sends the upper-cased value --
// MALE, FEMALE, NON_BINARY -- and shows the name capitalised).
const genderOptions = computed(() => Object.entries(GENDERS).map(([value, name]) => ({ value, name: name() })));

// The pending new address's sentence after the address: whether it waits 48 hours, and whether there is a current
// address to keep using until then.
const pendingSentEnd = computed(() => {
    const waits = !!user.value.pendingEmailWaits;
    const current = !!user.value.email;
    if (waits && current) return t('profile.info.pending.sent_end_later_current');
    if (waits) return t('profile.info.pending.sent_end_later');
    if (current) return t('profile.info.pending.sent_end_current');

    return t('profile.info.pending.sent_end');
});

// What changing the email does: two days' wait once the current one is verified, and the current address is told.
const emailChangeNote = computed(() => {
    const waits = !!user.value.emailVerifiedAt;
    const current = !!user.value.email;
    if (waits && current) return t('profile.info.email_change.note_later_tell');
    if (waits) return t('profile.info.email_change.note_later');
    if (current) return t('profile.info.email_change.note_tell');

    return t('profile.info.email_change.note');
});

// The same test the server makes (ProfileUpdateRequest::changesEmail): the address as typed, against the saved one.
const changingEmail = computed(() => (form.email.trim() || null) !== (user.value.email || null));

// In local time, like the day it's compared with (the server's rule is the real limit).
const maxDob = computed(() => format(subYears(new Date(), 10), 'yyyy-MM-dd'));

function edit() {
    form.defaults(savedValues());
    form.reset();
    form.clearErrors();
    saved.value = false;
    editing.value = true;
    nextTick(() => firstField.value?.focus());
}

function cancel() {
    if (form.processing) return;
    form.reset();
    form.clearErrors();
    editing.value = false;
    nextTick(() => editButton.value?.$el?.focus?.());
}

function save() {
    form.transform((data) => (changingEmail.value ? data : { ...data, current_password: undefined }))
        .patch(route('profile.update'), {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = false;
                saved.value = true;
                form.defaults(savedValues());
                form.reset();
                nextTick(() => editButton.value?.$el?.focus?.());
            },
            // A refusal keeps what they typed -- only the password is cleared.
            onError: () => form.reset('current_password'),
        });
}
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.info.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ editing ? t('profile.info.intro_editing') : t('profile.info.intro') }}
            </p>
        </header>

        <template v-if="!editing">
            <dl class="mt-6 grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-[10rem,1fr] sm:gap-y-3">
                <template v-for="detail in details" :key="detail.key">
                    <dt class="pt-2 font-medium text-gray-500 sm:pt-0">{{ detail.label }}</dt>
                    <dd class="break-words text-gray-900">
                        <template v-if="detail.value">
                            {{ detail.value }}
                            <span
                                v-if="detail.email"
                                class="ml-2 inline-block rounded-full border px-2 py-0.5 text-xs font-medium"
                                :class="user.emailVerifiedAt ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-900'"
                            >{{ user.emailVerifiedAt ? t('profile.info.verified') : t('profile.info.not_verified') }}</span>
                        </template>
                        <template v-else><span class="text-gray-400" aria-hidden="true">—</span><span class="sr-only">{{ t('profile.info.not_set') }}</span></template>
                    </dd>
                </template>
            </dl>

            <!-- SCRUM-427: a new address waiting for its owner to open the link sent to it. -->
            <div v-if="user.pendingEmail" role="status" class="mt-6 rounded-md border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900">
                <p v-if="user.pendingEmailEffectiveAt">
                    <span class="font-medium break-all">{{ user.pendingEmail }}</span>
                    {{ t('profile.info.pending.confirmed', { date: formatDateTime(user.pendingEmailEffectiveAt) }) }}
                </p>
                <p v-else>
                    {{ t('profile.info.pending.sent_start') }} <span class="font-medium break-all">{{ user.pendingEmail }}</span>{{ pendingSentEnd }}
                </p>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <SecondaryButton v-if="!user.pendingEmailEffectiveAt" type="button" :disabled="pendingBusy" @click="resendPending">{{ t('profile.info.pending.resend') }}</SecondaryButton>
                    <SecondaryButton type="button" :disabled="pendingBusy" @click="cancelPending">{{ t('profile.info.pending.keep') }}</SecondaryButton>
                    <span v-if="pendingMessage" class="text-sm">{{ pendingMessage }}</span>
                </div>
            </div>

            <div
                v-if="dobChangePendingApproval"
                role="status"
                class="mt-6 rounded-md border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-800"
            >{{ t('profile.info.dob_pending') }}</div>

            <CardActions>
                <PrimaryButton ref="editButton" @click="edit">{{ t('profile.info.edit') }}</PrimaryButton>
                <p v-if="saved" role="status" class="text-sm text-gray-600">{{ t('profile.common.saved') }}</p>
            </CardActions>
        </template>

        <form v-else class="mt-6 space-y-6" @submit.prevent="save">
            <div>
                <InputLabel for="firstName" :value="t('profile.info.fields.first_name')" />
                <TextInput id="firstName" ref="firstField" v-model="form.firstName" type="text" class="mt-1 block w-full" autocomplete="given-name" />
                <InputError class="mt-2" :message="form.errors.firstName" />
            </div>

            <div>
                <InputLabel for="lastName" :value="t('profile.info.fields.last_name')" />
                <TextInput id="lastName" v-model="form.lastName" type="text" class="mt-1 block w-full" autocomplete="family-name" />
                <InputError class="mt-2" :message="form.errors.lastName" />
            </div>

            <div>
                <InputLabel for="otherNames" :value="t('profile.info.fields.other_names')" />
                <TextInput id="otherNames" v-model="form.otherNames" type="text" class="mt-1 block w-full" autocomplete="additional-name" />
                <InputError class="mt-2" :message="form.errors.otherNames" />
            </div>

            <div>
                <InputLabel for="email" :value="t('profile.info.fields.email')" />
                <TextInput id="email" v-model="form.email" type="email" class="mt-1 block w-full" autocomplete="email" />
                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <!-- SCRUM-455: an account made with Google may have no password to confirm the change with. -->
            <SetPasswordPointer v-if="changingEmail && !passwordSet" :action="t('profile.password_pointer.actions.change_email')" />
            <div v-else-if="changingEmail" class="rounded-md border border-gray-200 bg-gray-50 p-4">
                <InputLabel for="profile_current_password" :value="t('profile.info.email_change.current_password')" />
                <p class="mt-1 text-xs text-gray-600">
                    {{ emailChangeNote }}
                </p>
                <TextInput
                    id="profile_current_password"
                    v-model="form.current_password"
                    type="password"
                    class="mt-2 block w-full"
                    autocomplete="current-password"
                />
                <InputError class="mt-2" :message="form.errors.current_password" />
            </div>

            <div>
                <InputLabel for="dob" :value="t('profile.info.fields.dob')" />
                <TextInput id="dob" v-model="form.dob" type="date" class="mt-1 block w-full" :max="maxDob" autocomplete="bday" />
                <InputError class="mt-2" :message="form.errors.dob" />
            </div>

            <div>
                <InputLabel for="gender" :value="t('profile.info.fields.gender')" />
                <Select
                    id="gender"
                    v-model="form.gender"
                    class="mt-1 block w-full"
                    :options="genderOptions"
                    :default-option="t('profile.info.select_gender')"
                />
                <InputError class="mt-2" :message="form.errors.gender" />
            </div>

            <div>
                <InputLabel for="country" :value="t('profile.info.fields.country')" />
                <CountrySelect
                    v-model="form.country"
                    input-id="country"
                    class="mt-1 block w-full"
                    :placeholder="t('profile.info.country_placeholder')"
                    :aria-label="t('profile.info.fields.country')"
                />
                <InputError class="mt-2" :message="form.errors.country" />
            </div>

            <InputError :message="form.errors.profile" />

            <CardActions>
                <PrimaryButton type="submit" :disabled="form.processing">{{ t('profile.common.save') }}</PrimaryButton>
                <SecondaryButton type="button" :disabled="form.processing" @click="cancel">{{ t('profile.common.cancel') }}</SecondaryButton>
            </CardActions>
        </form>
    </section>
</template>

// SCRUM-576 (SCRUM-573): a new adult's account in the super administrator's account setup forms
// (Components/Admin/AdminNewPersonFields.vue) -- its fields' names (as the server's errors use them), an empty form,
// and the form as the server takes it (the email trimmed, an empty username or country left out).
export const NEW_PERSON_FIELDS = ['firstName', 'lastName', 'email', 'username', 'dob', 'country']

export const blankNewPerson = () => ({ firstName: '', lastName: '', email: '', username: '', dob: '', country: '' })

export const newPersonPayload = (form) => ({
    ...form,
    email: form.email.trim(),
    username: form.username.trim() || null,
    country: form.country || null,
})

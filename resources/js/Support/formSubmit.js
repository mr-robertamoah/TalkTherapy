// SCRUM-517: the create/edit forms keep their state in Inertia's useForm(), but several of them post to JSON
// endpoints (api.*) through axios rather than an Inertia visit. These two helpers make such a submit behave like
// form.post() does: busy while it runs, old errors cleared, and a 422's field errors set on the form so each shows
// under its own field. Free of Vue so the Node tests can run them.

export const VALIDATION_ALERT = 'There has been a validation error. Please check your form.'

// Laravel's 422 `errors` ({ field: [messages] }) as useForm's setError() takes them ({ field: message }).
export function firstErrors(errors) {
    if (!errors || typeof errors !== 'object') return {}

    return Object.fromEntries(
        Object.entries(errors)
            .map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
            .filter(([, message]) => typeof message === 'string' && message !== ''),
    )
}

// Runs `request` (a function returning the axios promise) for `form`. Resolves, never rejects, with
// { ok: true, response } or { ok: false, invalid, message, error }: `invalid` when the failure was field errors
// (already set on the form), `message` the server's own message when it sent one (a refusal).
export async function sendForm(form, request) {
    form.clearErrors()
    form.processing = true

    try {
        return { ok: true, response: await request() }
    } catch (error) {
        const fieldErrors = error?.response?.status === 422 ? firstErrors(error.response.data?.errors) : {}
        const invalid = Object.keys(fieldErrors).length > 0

        if (invalid) form.setError(fieldErrors)

        return { ok: false, invalid, message: error?.response?.data?.message ?? null, error }
    } finally {
        form.processing = false
    }
}

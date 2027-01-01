/**
 * We'll load the axios HTTP library which allows us to easily issue requests
 * to our Laravel back-end. This library automatically handles sending the
 * CSRF token as a header based on the value of the "XSRF" token cookie.
 */

import { default as _ } from 'lodash';
window._ = _;

import axios from 'axios';
window.axios = axios;

window.axios.defaults.baseURL = `${import.meta.env.VITE_APP_URL}/api`
window.axios.defaults.withCredentials = true
window.axios.defaults.withXSRFToken = true
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

import { handleRefusal } from './Support/sessionEnded';

// SCRUM-359: once an account is suspended every API call is refused with this code -- send the
// page to the one place a suspended account can go instead of failing call by call. The path is
// route('suspended.show') (routes/web.php); Ziggy isn't loaded this early, so keep the two in step.
window.axios.interceptors.response.use(undefined, (error) => {
    if (error?.response?.status === 403 && error.response.data?.code === 'account_suspended' && window.location.pathname !== '/suspended') {
        window.location.assign('/suspended');
    }

    // SCRUM-586: likewise, someone who hasn't agreed to the current Terms of service is sent to agree. The path is
    // route('terms.accept.show') (routes/web.php).
    if (error?.response?.status === 403 && error.response.data?.code === 'terms_not_accepted' && window.location.pathname !== '/terms/accept') {
        window.location.assign('/terms/accept');
    }

    // SCRUM-288: a write refused because the therapy is paused (no active guardian) means this page is
    // stale -- reload its props so the paused banner shows and the controls lock. Once only: a page that
    // already shows the pause won't loop (its controls are off, so it doesn't send these).
    if (error?.response?.data?.code === 'guardian_required' && !window.__guardianPauseReloaded) {
        window.__guardianPauseReloaded = true;
        import('@inertiajs/vue3').then(({ router }) => router.reload({ preserveScroll: true }));
    }

    // SCRUM-423: the session ended (here, in another tab, or from another device) -- leave for the sign-in page and
    // close the live connection. Only on a page shown to someone signed in (sessionEnded.js); the caller still gets
    // the error.
    handleRefusal(error?.response?.status);

    return Promise.reject(error);
});

/**
 * Echo exposes an expressive API for subscribing to channels and listening
 * for events that are broadcast by Laravel. Echo and event broadcasting
 * allow your team to quickly build robust real-time web applications.
 */

import './echo';

<script setup>
import { ref, watch, computed, watchEffect, onBeforeUnmount, onMounted } from "vue";
import Dropdown from "@/Components/Dropdown.vue";
import DropdownLink from "@/Components/DropdownLink.vue";
import ResponsiveNavLink from "@/Components/ResponsiveNavLink.vue";
import NavLink from "@/Components/NavLink.vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import BecomeCounsellorButton from "@/Components/BecomeCounsellorButton.vue";
import useAlert from "@/Composables/useAlert";
import Alert from "@/Components/Alert.vue";
import RequestModal from "@/Components/RequestModal.vue";
import CreateTherapyButton from "@/Components/CreateTherapyButton.vue";
import Footer from "@/Components/Footer.vue";
import AppHeader from "@/Components/AppHeader.vue";
import useModal from '@/Composables/useModal';
import ContactUsModal from '@/Components/ContactUsModal.vue';
import { acquireCounsellorChannel, acquireUserChannel } from '@/Composables/sharedChannel';
import { checkSession } from '@/Support/sessionEnded';
import NavCountBadge from '@/Components/NavCountBadge.vue';
import { debounce } from 'lodash';
import NotificationBell from '@/Components/Notifications/NotificationBell.vue';
import EmailVerificationNotice from '@/Components/EmailVerificationNotice.vue';
import TwoFactorRequirementNotice from '@/Components/TwoFactorRequirementNotice.vue';
import LocaleOfferBar from '@/Components/LocaleOfferBar.vue';
import PaymentsSimulatedBanner from '@/Components/PaymentsSimulatedBanner.vue';
import { notificationsChanged } from '@/Composables/useNotifications';
import { t } from '@/Support/i18n';
import { sameOrigin } from '@/Support/sameOrigin';
import axios from 'axios';

const { modalData, showModal, closeModal } = useModal()

const { alertData, clearAlertData, setAlertData, setSuccessAlertData } = useAlert();

const page = usePage();

const props = defineProps({
  // SCRUM-516: a chat page -- exactly the screen's height, the page's own content (its message list) the only thing that
  // scrolls, no footer. Not while the phone menu is open: that can be taller than the screen.
  fill: { type: Boolean, default: false },
  // SCRUM-590: the footer's variant (Components/Footer.vue) -- AdminLayout's is the compact 'admin' one.
  footer: { type: String, default: 'full' },
  // SCRUM-590: where the skip link jumps (AdminLayout: past its side menu).
  skipTarget: { type: String, default: 'main-content' },
});

// SCRUM-590: who the header and footer are for. A suspended account (auth.suspended, HandleInertiaRequestsV2) sees only
// what it may use -- Privacy, Help and support, Contact us, Sign out -- and nothing here calls the app's API or joins
// its channels for it (the server refuses them, and a refusal would send the page to /suspended).
// SCRUM-586: the same for an account that hasn't agreed to the current Terms of service yet (auth.termsPending) -- until it
// does, the server keeps to the same short list (RequireTermsAcceptance).
const restricted = computed(() => !!page.props.auth?.suspended || !!page.props.auth?.termsPending);
const signedIn = computed(() => !!page.props.auth?.user && !restricted.value);
const headerVariant = computed(() => {
  if (restricted.value) return 'suspended';

  return page.props.auth?.user ? 'app' : 'guest';
});
const footerVariant = computed(() => (headerVariant.value === 'suspended' ? 'suspended' : props.footer));

const listening = ref(false);

onBeforeUnmount(() => {
  // SCRUM-368/386: both shared with the therapy page -- released, not left (see sharedChannel.js),
  // so a group page's own handlers on users.{id} survive this layout unmounting.
  userChannel?.release();
  userChannel = null;
  counsellorChannel?.release();
  counsellorChannel = null;
});

let userChannel = null;
let counsellorChannel = null;

watchEffect(() => {
  if (page.props.errorMessage?.length) {
    setAlertData({
      show: true,
      type: "failed",
      message: page.props.errorMessage,
    });
  }

  // SCRUM-371: a page visit that failed and was sent back here.
  if (page.props.failureAlert?.length) {
    setAlertData({
      show: true,
      type: "failed",
      message: page.props.failureAlert,
      // SCRUM-583: one that asks to contact support gets the link (Alert.vue).
      code: page.props.failureAlertCode,
    });
  }

  // SCRUM-491: a page visit that succeeded and has something to say (e.g. recordings kept for a complaint).
  if (page.props.successAlert?.length) {
    setAlertData({
      show: true,
      type: "success",
      time: 8000,
      message: page.props.successAlert,
    });
  }

  // SCRUM-41: back from the link in the verification email.
  if (page.props.verificationStatus === "email-verified") {
    setAlertData({
      show: true,
      type: "successs",
      time: 5000,
      message: t('layout.alerts.email_verified'),
    });
  }

  // SCRUM-427: back from the link confirming a new email (signed in).
  // SCRUM-483: worded only when shown, so the effect below depends on the locale only on a page with such a status
  // (a late-arriving language there re-shows that page's flash alerts -- accepted, see the decision log).
  const emailChange = {
    'email-change-confirmed': ['successs', () => t('layout.alerts.email_change.confirmed')],
    'email-change-waiting': ['successs', () => t('layout.alerts.email_change.waiting')],
    'email-change-invalid': ['failed', () => t('layout.alerts.email_change.invalid')],
    'email-change-taken': ['failed', () => t('layout.alerts.email_change.taken')],
  }[page.props.verificationStatus];
  if (emailChange) {
    setAlertData({ show: true, type: emailChange[0], time: 6000, message: emailChange[1]() });
  }

  if (page.props.message?.length) {
    setAlertData({
      show: true,
      type: "successs",
      time: 4000,
      message: page.props.message,
    });
  }

  if (signedIn.value && page.props.auth.user?.id && !listening.value) {
    listening.value = true;
    userChannel = acquireUserChannel(page.props.auth.user.id);
    userChannel
      // SCRUM-359: leave for the suspended page the moment an account is suspended (the server
      // refuses everything else from then on anyway).
      .listen(".account.suspended", () => router.visit(route("suspended.show")))
      // SCRUM-423: one of this account's sessions may have ended -- ask whether this page's still stands.
      .listen(".session.check", () => checkSession({ force: true }))
      // SCRUM-288: this account's therapy was paused (no active guardian) or resumed. The events
      // carry nothing; reloading the page's props shows the banner and locks or unlocks the controls.
      .listen(".guardian-access.paused", () => router.reload({ preserveScroll: true }))
      .listen(".guardian-access.resumed", () => router.reload({ preserveScroll: true }))
      // SCRUM-386: a new request to join one of this account's groups (ids only) -- an open
      // Requests list picks it up; the group's own page refetches itself (useTherapyState).
      .listen(".group-therapy.membership-requested", () => requestsRefreshKey.value++)
      // SCRUM-39: a notification was stored or marked read (nothing in it) -- the bell refetches.
      .listen(".notifications.changed", () => {
        notificationsChanged();
        refreshPendingRequests();
      })
      .notification(
      (notification) => {

        // forType is "Therapy" or "Group Therapy". Session-join fixes: no pop-up on the therapy's own page or its chat.
        const individual = notification.forType == "Therapy";
        const onTherapy = [
          individual ? "therapies.get" : "group.therapies.get",
          individual ? "therapies.chat" : "group.therapies.chat",
        ].some((name) => route().current(name, notification.forId));

        if (["session.due", "discussion.due"].includes(notification.type) && !onTherapy) {
          const key = notification.forType == "Therapy" ? "therapyId" : "groupTherapyId";
          const replacements = { for_type: notification.forType, for_name: notification.forName };
          // A member who may not see a paid session yet gets no name (SCRUM-604): never a literal "null".
          const message = notification.type == "discussion.due"
            ? t('layout.alerts.discussion_soon', { ...replacements, name: notification.discussion.name })
            : notification.session?.name
              ? t('layout.alerts.session_soon', { ...replacements, name: notification.session.name })
              : t('layout.alerts.paid_session_soon', replacements);
          setSuccessAlertData({
            message,
            time: 20000,
            // Session-join fixes: a session's pop-up opens where the server says (its chat page when online).
            data: { [key]: notification.forId, url: notification.url },
          });
          return;
        }

        // Session-join fixes: only sessions send a status pop-up to this channel (a discussion's status notice is
        // stored and emailed to its counsellors, never broadcast) -- the "discusssion.status" entry matched nothing.
        if (
          notification.type == "session.status" &&
          !onTherapy &&
          alertData.value.message !== notification.message
        ) {
          const key = notification.forType == "Therapy" ? "therapyId" : "groupTherapyId";
          setSuccessAlertData({
            message: notification.message,
            time: 20000,
            data: {
              [key]: notification.forId,
              url: notification.url,
            },
          });
        }
      }
    );

    if (page.props.auth.user.counsellor) {
      counsellorChannel = acquireCounsellorChannel(page.props.auth.user.counsellor.id);
      counsellorChannel
        .notification((notification) => {

          if (notification.type == "discussion.counsellor.removed") {

            setSuccessAlertData({
              message: t('layout.alerts.discussion_removed', { for_type: notification.forType, for_name: notification.forName }),
              time: 20000,
            });
          }

          if (notification.type == "discussion.due") {

            setSuccessAlertData({
              message: t('layout.alerts.discussion_due', { for_type: notification.forType, name: notification.discussion.name, for_name: notification.forName }),
              time: 20000,
            });
          }
        })
        .listen(".discussion.request.response", (data) => {
          const key = data.forType == "Therapy" ? "therapyId" : "groupTherapyId";
          const replacements = { counsellor: data.counsellorName ?? t('layout.alerts.a_counsellor'), status: data.status.toLowerCase(), for_name: data.forName };

          setSuccessAlertData({
            // SCRUM-372: this listener lacked its leading dot, so it never fired.
            message: data.forType == "Therapy" ? t('layout.alerts.discussion_response_therapy', replacements) : t('layout.alerts.discussion_response_group', replacements),
            time: 20000,
            data: {
              [key]: data.forId,
            },
          });
        });
    }
  }
});

const showRequest = ref(false);
const requestsRefreshKey = ref(0);

// SCRUM-512: the Requests badge -- pending requests waiting on this person's answer. Its own small JSON route, fetched
// once the page is up and whenever the list may have changed (like the admin badges), so no page waits on it.
const pendingRequests = ref(0);
const pendingRequestsLabel = computed(() => (pendingRequests.value > 99 ? "99+" : String(pendingRequests.value)));
const pendingRequestsText = computed(() => t("layout.nav.requests_pending", { count: pendingRequestsLabel.value }));
// Debounced: a closing dialog, a notification and a list refresh often come together.
const refreshPendingRequests = debounce(fetchPendingRequests, 500);
function fetchPendingRequests() {
  if (!signedIn.value) return;
  axios
    .get(route("requests.pending_count"))
    .then((res) => {
      pendingRequests.value = Number(res.data?.count) || 0;
    })
    // A badge is a hint: a failed fetch keeps the last count.
    .catch(() => {});
}
onMounted(fetchPendingRequests);
onBeforeUnmount(() => refreshPendingRequests.cancel());
watch(requestsRefreshKey, refreshPendingRequests);
const showingNavigationDropdown = ref(false);
const filling = computed(() => props.fill && !showingNavigationDropdown.value);
const showBecomeCounsellorButton = computed(() => {
  return !(
    route().current() == "profile.show" ||
    route().params?.counsellorId == usePage().props.auth.user?.counsellor?.id
  );
});
const showCounsellorLink = computed(() => {
  return (
    usePage().props.auth.user?.counsellor &&
    !(route().params?.counsellorId == usePage().props.auth.user?.counsellor?.id)
  );
});
const showAdministratorLink = computed(() => {
  return usePage().props.auth.user?.isAdmin && route().current() != "administrator";
});
const showTherapiesLink = computed(() => {
  return usePage().props.auth.user && route().current() != "therapies";
});
// SCRUM-168: any authenticated user, not just counsellors -- the page itself (SCRUM-167/168)
// shows counsellor-only sections conditionally and always shows the member-memberships section.
// SCRUM-600: only while organisations are switched on for this server.
const showMyOrganizationsLink = computed(() => {
  return (
    usePage().props.auth.user &&
    usePage().props.features?.organizations &&
    route().current() != "organizations.mine.dashboard"
  );
});
// SCRUM-518: the top-level links, the same list for the desktop bar and the phone menu (Requests, a dialog, follows
// them in both). Home for everyone; a counsellor's own dashboard and calendar (SCRUM-391, SCRUM-213) only for
// counsellors -- neither means anything to anyone else.
const primaryLinks = computed(() => {
  const user = page.props.auth.user;
  if (!user) return [];

  const links = [{ key: "home", route: "home", label: t("layout.nav.home") }];
  // SCRUM-524: a client's upcoming sessions -- in the bar for anyone without a counsellor's dashboard and calendar
  // (everyone has it in the account menu).
  if (!user.counsellor) {
    links.push({ key: "my_sessions", route: "sessions.mine", label: t("layout.nav.my_sessions") });
  }
  if (user.counsellor) {
    links.push(
      { key: "dashboard", route: "counsellor.dashboard", label: t("layout.nav.my_dashboard") },
      { key: "calendar", route: "counsellor.calendar", label: t("layout.nav.calendar") },
    );
  }

  return links.map((link) => ({ ...link, href: route(link.route), active: route().current(link.route) }));
});
// SCRUM-524: account-menu shortcuts, the same in the desktop dropdown and the phone menu -- My sessions, a guardian's
// hub (anyone with a ward), the journal and "What we hold about you" (all of them the person's own; the pages check).
const accountShortcuts = computed(() => {
  const user = page.props.auth.user;
  if (!user) return [];

  return [
    { key: "my_sessions", route: "sessions.mine", label: t("layout.nav.my_sessions") },
    user.isGuardian ? { key: "my_wards", route: "guardian.wards", label: t("layout.nav.my_wards") } : null,
    { key: "journal", route: "profile.journal", label: t("layout.nav.journal") },
    { key: "your_data", route: "profile.your-data", label: t("layout.nav.your_data") },
  ]
    .filter((link) => link && !route().current(link.route))
    .map((link) => ({ ...link, href: route(link.route) }));
});
// The account menu's links, the same in the desktop dropdown and the phone menu (Log out follows them).
const accountLinks = computed(() => {
  const user = page.props.auth.user;
  if (!user) return [];

  return [
    route().current() !== "profile.show" ? { key: "profile", href: route("profile.show"), label: t("layout.nav.user_profile") } : null,
    showCounsellorLink.value ? { key: "counsellor", href: route("counsellor.show", user.counsellor.id), label: t("layout.nav.counsellor_profile") } : null,
    // SCRUM-522
    user.counsellor && !route().current("counsellor.settings") ? { key: "counsellor_settings", href: route("counsellor.settings", user.counsellor.id), label: t("layout.nav.counsellor_settings") } : null,
    showTherapiesLink.value ? { key: "therapies", href: route("therapies"), label: t("layout.nav.therapies") } : null,
    ...accountShortcuts.value,
    !route().current("payments") ? { key: "payments", href: route("payments"), label: t("layout.nav.payments") } : null,
    showMyOrganizationsLink.value ? { key: "organizations", href: route("organizations.mine.dashboard"), label: t("layout.nav.my_organizations") } : null,
    showAdministratorLink.value ? { key: "administrator", href: route("administrator"), label: t("layout.nav.administrator") } : null,
    !route().current("about") ? { key: "about", href: route("about"), label: t("layout.nav.about") } : null,
  ].filter(Boolean);
});
// SCRUM-590: what the footer offers, for a full-height chat page (no footer) -- in its account menu instead.
const footerEssentials = computed(() => [
  { key: "help", href: route("support"), label: t("layout.footer.help_center") },
  { key: "privacy", href: route("privacy"), label: t("layout.footer.privacy") },
  // SCRUM-586
  { key: "terms", href: route("terms"), label: t("layout.footer.terms") },
]);
const dropdownButtonClass = "block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 transition duration-150 ease-in-out";
const menuButtonClass = "block w-full ps-3 pe-4 py-2 border-l-4 border-transparent text-start text-sm font-medium text-gray-600 hover:text-gray-800 hover:bg-gray-50 hover:border-gray-300 focus:outline-none focus:text-gray-800 focus:bg-gray-50 focus:border-gray-300 transition duration-150 ease-in-out";
const requestsNavClass = computed(() => [
  "inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 focus:outline-none transition duration-150 ease-in-out",
  showRequest.value
    ? "border-indigo-400 text-gray-900 focus:border-indigo-700"
    : "border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:text-gray-700 focus:border-gray-300",
]);

// A clicked pop-up: where the server said (a session's, e.g. its chat page) when it is this site, else the therapy or
// group therapy it is about.
function goToTherapy(data) {
  if (data?.url && sameOrigin(data.url)) return router.get(data.url);
  if (data?.groupTherapyId) return router.get(route("group.therapies.get", { groupTherapyId: data.groupTherapyId }));
  if (data?.therapyId) router.get(route("therapies.get", { therapyId: data.therapyId }));
}
</script>

<template>
  <div v-bind="$attrs">
    <div class="bg-stone-100 flex flex-col" :class="filling ? 'h-[100dvh] overflow-hidden' : 'min-h-screen'">
      <!-- SCRUM-590: the shared header (Components/AppHeader.vue); this layout fills in a signed-in account's navigation. -->
      <AppHeader
        v-model:menu-open="showingNavigationDropdown"
        :variant="headerVariant"
        :skip-target="skipTarget"
        :menu-label="pendingRequests ? `${t('layout.nav.menu')} (${pendingRequestsText})` : t('layout.nav.menu')"
        :menu-dot="!!pendingRequests"
      >
        <template v-if="signedIn" #start>
          <!-- Navigation Links -->
          <div class="hidden space-x-12 sm:-my-px sm:ms-10 sm:flex">
            <CreateTherapyButton class="flex items-center" />
            <BecomeCounsellorButton
              v-if="showBecomeCounsellorButton"
              class="flex items-center"
              :text="t('layout.nav.become_counsellor')"
            />
          </div>
        </template>

        <!-- SCRUM-518: the top-level links -- beside the logo from lg, their own row under the bar from sm to lg. -->
        <template v-if="signedIn" #links>
          <div class="hidden sm:flex order-last w-full h-12 gap-6 border-t border-gray-100 lg:order-none lg:w-auto lg:h-auto lg:flex-1 lg:border-t-0 lg:ms-6">
            <NavLink
              v-for="link in primaryLinks"
              :key="link.key"
              :href="link.href"
              :active="link.active"
              :aria-current="link.active ? 'page' : undefined"
            >
              {{ link.label }}
            </NavLink>
            <button type="button" :class="requestsNavClass" @click="showRequest = true">
              {{ t('layout.nav.requests') }}
              <NavCountBadge v-if="pendingRequests" :count="pendingRequestsLabel" :label="pendingRequestsText" />
            </button>
          </div>
        </template>

        <template v-if="signedIn" #end>
          <!-- SCRUM-39: the notification bell, on every size. -->
          <NotificationBell />
          <div class="hidden sm:flex sm:items-center sm:ms-3">
            <!-- Settings Dropdown -->
            <div class="ms-3 relative">
              <Dropdown align="right" width="48">
                <template #trigger>
                  <span class="inline-flex rounded-md">
                    <button
                      type="button"
                      class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none transition ease-in-out duration-150"
                    >
                      {{ $page.props.auth.user.username }}

                      <svg
                        class="ms-2 -me-0.5 h-4 w-4"
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        aria-hidden="true"
                      >
                        <path
                          fill-rule="evenodd"
                          d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                          clip-rule="evenodd"
                        />
                      </svg>
                    </button>
                  </span>
                </template>

                <template #content>
                  <DropdownLink v-for="link in accountLinks" :key="link.key" :href="link.href">
                    {{ link.label }}
                  </DropdownLink>
                  <!-- SCRUM-590: a full-height chat has no footer -- its essentials are here. -->
                  <template v-if="fill">
                    <DropdownLink v-for="link in footerEssentials" :key="link.key" :href="link.href">
                      {{ link.label }}
                    </DropdownLink>
                    <button type="button" :class="dropdownButtonClass" @click="showModal('contact')">
                      {{ t('layout.footer.contact_us') }}
                    </button>
                  </template>
                  <DropdownLink :href="route('logout')" method="post" as="button">
                    {{ t('layout.nav.log_out') }}
                  </DropdownLink>
                </template>
              </Dropdown>
            </div>
          </div>
        </template>

        <template v-if="signedIn" #below>
          <div id="home-nav-id" class="relative"></div>
        </template>

        <template v-if="signedIn" #after-bar>
          <CreateTherapyButton class="block sm:hidden mb-2 ml-4" />
        </template>

        <!-- Responsive Navigation Menu -->
        <template v-if="signedIn" #menu>
          <!-- SCRUM-518: the same top-level links as the desktop bar, in the same order. -->
          <div class="pt-2 space-y-1">
            <ResponsiveNavLink
              v-for="link in primaryLinks"
              :key="link.key"
              :href="link.href"
              :active="link.active"
              :aria-current="link.active ? 'page' : undefined"
            >
              {{ link.label }}
            </ResponsiveNavLink>
            <button
              type="button"
              @click="showRequest = true"
              class="flex items-center justify-between"
              :class="[
                showRequest
                  ? 'w-full ps-3 pe-4 py-2 border-l-4 border-indigo-400 text-start text-sm font-medium text-indigo-700 bg-indigo-50 focus:outline-none focus:text-indigo-800 focus:bg-indigo-100 focus:border-indigo-700 transition duration-150 ease-in-out'
                  : 'w-full ps-3 pe-4 py-2 border-l-4 border-transparent text-start text-sm font-medium text-gray-600 hover:text-gray-800 hover:bg-gray-50 hover:border-gray-300 focus:outline-none focus:text-gray-800 focus:bg-gray-50 focus:border-gray-300 transition duration-150 ease-in-out',
              ]"
            >
              {{ t('layout.nav.requests') }}
              <NavCountBadge v-if="pendingRequests" :count="pendingRequestsLabel" :label="pendingRequestsText" />
            </button>
          </div>
          <div class="pt-2 pb-3 space-y-1">
            <BecomeCounsellorButton
              v-if="showBecomeCounsellorButton"
              :text="t('layout.nav.become_counsellor')"
              class="ml-4"
            />
          </div>

          <!-- Responsive Settings Options -->
          <div class="pt-4 pb-1 border-t border-gray-200">
            <div class="px-4">
              <div class="font-medium text-base text-gray-800">
                {{ $page.props.auth.user.username }}
              </div>
              <div class="font-medium text-sm text-gray-500">
                {{ $page.props.auth.user.email }}
              </div>
            </div>

            <div class="mt-3 space-y-1">
              <ResponsiveNavLink v-for="link in accountLinks" :key="link.key" :href="link.href">
                {{ link.label }}
              </ResponsiveNavLink>
              <!-- SCRUM-590: a full-height chat has no footer -- its essentials are here. -->
              <template v-if="fill">
                <ResponsiveNavLink v-for="link in footerEssentials" :key="link.key" :href="link.href">
                  {{ link.label }}
                </ResponsiveNavLink>
                <button type="button" :class="menuButtonClass" @click="showModal('contact')">
                  {{ t('layout.footer.contact_us') }}
                </button>
              </template>
              <ResponsiveNavLink :href="route('logout')" method="post" as="button">
                {{ t('layout.nav.log_out') }}
              </ResponsiveNavLink>
            </div>
          </div>
        </template>
      </AppHeader>

      <!-- SCRUM-561: payments are simulated on this server (a testing server) -- every page says so. -->
      <PaymentsSimulatedBanner />
      <!-- SCRUM-41: in the page's flow, so it never covers the help button or a chat. -->
      <EmailVerificationNotice v-if="signedIn" />
      <!-- SCRUM-34d: administrators who still need two-factor sign-in. -->
      <TwoFactorRequirementNotice v-if="signedIn" />
      <!-- SCRUM-485: the one-time offer to switch to the browser's language. -->
      <LocaleOfferBar v-if="headerVariant !== 'suspended'" />

      <!-- Page Content -->
      <!-- SCRUM-485: focusable by script only (LocaleOfferBar moves focus here once answered), and the skip link's target.
           SCRUM-590: the page's heading is inside it (it was a second banner landmark beside the header's). -->
      <main id="main-content" tabindex="-1" class="flex-1 focus:outline-none" :class="{ 'min-h-0 flex flex-col': filling }">
        <!-- Page Heading -->
        <div class="bg-white shadow shrink-0" v-if="$slots.header">
          <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" :class="filling ? 'py-3 sm:py-4' : 'py-6'">
            <slot name="header" />
          </div>
        </div>
        <slot />
      </main>

      <!-- Footer (SCRUM-590: the shared one; a full-height chat has none -- its links are in the account menu). -->
      <Footer v-if="!filling" :variant="footerVariant" @contact-us="() => showModal('contact')" />
    </div>
  </div>

  <Alert
    :show="alertData.show"
    :type="alertData.type"
    :clickedData="alertData.data"
    :code="alertData.code"
    :message="alertData.message"
    :time="alertData.time"
    @close="clearAlertData"
    @clicked="
      (data) => {
        goToTherapy(data);
      }
    "
  />

  <RequestModal
    v-if="signedIn"
    :show="showRequest"
    :refresh-key="requestsRefreshKey"
    @close-modal="
      () => {
        showRequest = false;
        refreshPendingRequests();
      }
    "
  />

  <ContactUsModal
    :show="modalData.show && modalData.type == 'contact'"
    @close-modal="closeModal"
  />
</template>

<script setup>
import { ref, watch, computed, watchEffect, onBeforeUnmount, onMounted } from "vue";
import ApplicationLogo from "@/Components/ApplicationLogo.vue";
import Dropdown from "@/Components/Dropdown.vue";
import DropdownLink from "@/Components/DropdownLink.vue";
import ResponsiveNavLink from "@/Components/ResponsiveNavLink.vue";
import NavLink from "@/Components/NavLink.vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import BecomeCounsellorButton from "@/Components/BecomeCounsellorButton.vue";
import StyledLink from "@/Components/StyledLink.vue";
import useAlert from "@/Composables/useAlert";
import Alert from "@/Components/Alert.vue";
import RequestModal from "@/Components/RequestModal.vue";
import CreateTherapyButton from "@/Components/CreateTherapyButton.vue";
import Footer from "@/Components/Footer.vue";
import useModal from '@/Composables/useModal';
import ContactUsModal from '@/Components/ContactUsModal.vue';
import { acquireCounsellorChannel, acquireUserChannel } from '@/Composables/sharedChannel';
import { checkSession } from '@/Support/sessionEnded';
import { noteIfContactSupport } from '@/Support/contactSupport';
import NavCountBadge from '@/Components/NavCountBadge.vue';
import { debounce } from 'lodash';
import NotificationBell from '@/Components/Notifications/NotificationBell.vue';
import EmailVerificationNotice from '@/Components/EmailVerificationNotice.vue';
import TwoFactorRequirementNotice from '@/Components/TwoFactorRequirementNotice.vue';
import LocaleOfferBar from '@/Components/LocaleOfferBar.vue';
import PaymentsSimulatedBanner from '@/Components/PaymentsSimulatedBanner.vue';
import { notificationsChanged } from '@/Composables/useNotifications';
import { t } from '@/Support/i18n';
import axios from 'axios';

const { modalData, showModal, closeModal } = useModal()

const { alertData, clearAlertData, setAlertData, setSuccessAlertData } = useAlert();

const page = usePage();

const props = defineProps({
  // SCRUM-516: a chat page -- exactly the screen's height, the page's own content (its message list) the only thing that
  // scrolls, no footer. Not while the phone menu is open: that can be taller than the screen.
  fill: { type: Boolean, default: false },
});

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
    // SCRUM-583: one that asks to contact support gets the link (Alert.vue).
    noteIfContactSupport({ code: page.props.failureAlertCode, message: page.props.failureAlert });
    setAlertData({
      show: true,
      type: "failed",
      message: page.props.failureAlert,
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

  if (page.props.auth.user?.id && !listening.value) {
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

        const therapyRoute =
          notification.forType == "Therapy" ? "therapies.get" : "group.therapies.get";

        if (
          ["session.due", "discussion.due"].includes(notification.type) &&
          !route().current(therapyRoute, notification.forId)
        ) {
          const key = notification.forType == "Therapy" ? "therapyId" : "groupTherapyId";
          let name = notification.session.name;
          let type = "session";

          if (notification.type == "discussion.due") {
            name = notification.discussion.name;
            type = "discussion";
          }

          const replacements = { for_type: notification.forType, name, for_name: notification.forName };
          setSuccessAlertData({
            message: type == "session" ? t('layout.alerts.session_soon', replacements) : t('layout.alerts.discussion_soon', replacements),
            time: 20000,
            data: {
              [key]: notification.forId,
            },
          });
          return;
        }

        if (
          ["session.status", "discusssion.status"].includes(notification.type) &&
          !route().current(therapyRoute, notification.forId) &&
          alertData.value.message !== notification.message
        ) {
          const key = notification.forType == "Therapy" ? "therapyId" : "groupTherapyId";
          setSuccessAlertData({
            message: notification.message,
            time: 20000,
            data: {
              [key]: notification.forId,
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
  if (!usePage().props.auth.user) return;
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
const showMyOrganizationsLink = computed(() => {
  return (
    usePage().props.auth.user &&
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
const requestsNavClass = computed(() => [
  "inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 focus:outline-none transition duration-150 ease-in-out",
  showRequest.value
    ? "border-indigo-400 text-gray-900 focus:border-indigo-700"
    : "border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:text-gray-700 focus:border-gray-300",
]);

function goToTherapy(data) {
  router.get(route(`therapies.get`, { therapyId: data.therapyId }));
}
</script>

<template>
  <div v-bind="$attrs">
    <div class="bg-stone-100 flex flex-col" :class="filling ? 'h-[100dvh] overflow-hidden' : 'min-h-screen'">
      <nav class="bg-white border-b border-gray-100 shrink-0">
        <!-- Primary Navigation Menu -->
        <div class="mx-auto px-4 sm:px-6 lg:px-8">
          <div class="flex flex-wrap justify-between min-h-16 gap-x-4">
            <div class="flex">
              <!-- Logo -->
              <div class="shrink-0 flex items-center">
                <Link :href="route('home')">
                  <ApplicationLogo class="block h-10 w-10 xl:h-12 xl:w-12" />
                </Link>
              </div>

              <!-- Navigation Links -->
              <div
                v-if="$page.props.auth.user"
                class="hidden space-x-12 sm:-my-px sm:ms-10 sm:flex"
              >
                <CreateTherapyButton class="flex items-center" />
                <BecomeCounsellorButton
                  v-if="showBecomeCounsellorButton"
                  class="flex items-center"
                  :text="t('layout.nav.become_counsellor')"
                />
              </div>
            </div>

            <!-- SCRUM-518: the top-level links -- beside the logo from lg, their own row under the bar from sm to lg. -->
            <div
              v-if="$page.props.auth.user"
              class="hidden sm:flex order-last w-full h-12 gap-6 border-t border-gray-100 lg:order-none lg:w-auto lg:h-auto lg:flex-1 lg:border-t-0 lg:ms-6"
            >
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

            <div v-if="$page.props.auth.user" class="flex items-center">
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
                      <DropdownLink
                        v-if="route().current() !== 'profile.show'"
                        :href="route('profile.show')"
                      >
                        {{ t('layout.nav.user_profile') }}
                      </DropdownLink>
                      <DropdownLink
                        v-if="showCounsellorLink"
                        :href="
                          route('counsellor.show', $page.props.auth.user?.counsellor.id)
                        "
                      >
                        {{ t('layout.nav.counsellor_profile') }}
                      </DropdownLink>
                      <!-- SCRUM-522 -->
                      <DropdownLink
                        v-if="$page.props.auth.user?.counsellor && !route().current('counsellor.settings')"
                        :href="route('counsellor.settings', $page.props.auth.user.counsellor.id)"
                      >
                        {{ t('layout.nav.counsellor_settings') }}
                      </DropdownLink>
                      <DropdownLink v-if="showTherapiesLink" :href="route('therapies')">
                        {{ t('layout.nav.therapies') }}
                      </DropdownLink>
                      <DropdownLink v-for="link in accountShortcuts" :key="link.key" :href="link.href">
                        {{ link.label }}
                      </DropdownLink>
                      <DropdownLink v-if="!route().current('payments')" :href="route('payments')">
                        {{ t('layout.nav.payments') }}
                      </DropdownLink>
                      <DropdownLink v-if="showMyOrganizationsLink" :href="route('organizations.mine.dashboard')">
                        {{ t('layout.nav.my_organizations') }}
                      </DropdownLink>
                      <DropdownLink
                        v-if="showAdministratorLink"
                        :href="route('administrator')"
                      >
                        {{ t('layout.nav.administrator') }}
                      </DropdownLink>
                      <DropdownLink
                        v-if="!route().current('about')"
                        :href="route('about')"
                      >
                        {{ t('layout.nav.about') }}
                      </DropdownLink>
                      <DropdownLink :href="route('logout')" method="post" as="button">
                        {{ t('layout.nav.log_out') }}
                      </DropdownLink>
                    </template>
                  </Dropdown>
                </div>
              </div>

              <!-- Hamburger -->
              <div class="-me-2 flex items-center sm:hidden">
                <button type="button"
                  :aria-label="pendingRequests ? `${t('layout.nav.menu')} (${pendingRequestsText})` : t('layout.nav.menu')"
                  :aria-expanded="showingNavigationDropdown ? 'true' : 'false'"
                  @click="showingNavigationDropdown = !showingNavigationDropdown"
                  class="relative inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out"
                >
                  <svg
                    class="h-6 w-6"
                    stroke="currentColor"
                    fill="none"
                    viewBox="0 0 24 24"
                  >
                    <path
                      :class="{
                        hidden: showingNavigationDropdown,
                        'inline-flex': !showingNavigationDropdown,
                      }"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      stroke-width="2"
                      d="M4 6h16M4 12h16M4 18h16"
                    />
                    <path
                      :class="{
                        hidden: !showingNavigationDropdown,
                        'inline-flex': showingNavigationDropdown,
                      }"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      stroke-width="2"
                      d="M6 18L18 6M6 6l12 12"
                    />
                  </svg>
                  <span v-if="pendingRequests && !showingNavigationDropdown" class="absolute top-1 end-1 h-2 w-2 rounded-full bg-red-600" aria-hidden="true"></span>
                </button>
              </div>
            </div>
            <div class="flex justify-start items-center" v-else>
              <div
                class="hidden sm:flex justify-start items-center overflow-hidden overflow-x-auto gap-2"
              >
                <StyledLink
                  :href="route('login')"
                  v-if="!route().current('login')"
                  :text="t('layout.nav.guest_login')"
                />
                <StyledLink
                  :href="route('register')"
                  v-if="!route().current('register')"
                  :text="t('layout.nav.guest_register')"
                />
                <StyledLink
                  :href="route('about')"
                  v-if="!route().current('about')"
                  :text="t('layout.nav.guest_about')"
                />
              </div>

              <!-- Hamburger -->
              <div class="-me-2 flex items-center sm:hidden">
                <button
                  @click="showingNavigationDropdown = !showingNavigationDropdown"
                  class="inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out"
                >
                  <svg
                    class="h-6 w-6"
                    stroke="currentColor"
                    fill="none"
                    viewBox="0 0 24 24"
                  >
                    <path
                      :class="{
                        hidden: showingNavigationDropdown,
                        'inline-flex': !showingNavigationDropdown,
                      }"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      stroke-width="2"
                      d="M4 6h16M4 12h16M4 18h16"
                    />
                    <path
                      :class="{
                        hidden: !showingNavigationDropdown,
                        'inline-flex': showingNavigationDropdown,
                      }"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      stroke-width="2"
                      d="M6 18L18 6M6 6l12 12"
                    />
                  </svg>
                </button>
              </div>
            </div>
          </div>
          <div id="home-nav-id" class="relative"></div>
        </div>
        <CreateTherapyButton
          v-if="$page.props.auth.user"
          class="block sm:hidden mb-2 ml-4"
        />

        <!-- Responsive Navigation Menu -->
        <div
          :class="{
            block: showingNavigationDropdown,
            hidden: !showingNavigationDropdown,
          }"
          class="sm:hidden"
        >
          <!-- SCRUM-518: the same top-level links as the desktop bar, in the same order. -->
          <div v-if="$page.props.auth.user" class="pt-2 space-y-1">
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
          <div></div>
          <div class="pt-4 pb-1 border-t border-gray-200" v-if="$page.props.auth.user">
            <div class="px-4">
              <div class="font-medium text-base text-gray-800">
                {{ $page.props.auth.user.username }}
              </div>
              <div class="font-medium text-sm text-gray-500">
                {{ $page.props.auth.user.email }}
              </div>
            </div>

            <div class="mt-3 space-y-1">
              <ResponsiveNavLink
                v-if="route().current() !== 'profile.show'"
                :href="route('profile.show')"
              >
                {{ t('layout.nav.user_profile') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink
                v-if="showCounsellorLink"
                :href="route('counsellor.show', $page.props.auth.user?.counsellor.id)"
              >
                {{ t('layout.nav.counsellor_profile') }}
              </ResponsiveNavLink>
              <!-- SCRUM-522 -->
              <ResponsiveNavLink
                v-if="$page.props.auth.user?.counsellor && !route().current('counsellor.settings')"
                :href="route('counsellor.settings', $page.props.auth.user.counsellor.id)"
              >
                {{ t('layout.nav.counsellor_settings') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink v-if="showTherapiesLink" :href="route('therapies')">
                {{ t('layout.nav.therapies') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink v-for="link in accountShortcuts" :key="link.key" :href="link.href">
                {{ link.label }}
              </ResponsiveNavLink>
              <ResponsiveNavLink v-if="!route().current('payments')" :href="route('payments')">
                {{ t('layout.nav.payments') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink v-if="showMyOrganizationsLink" :href="route('organizations.mine.dashboard')">
                {{ t('layout.nav.my_organizations') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink
                v-if="showAdministratorLink"
                :href="route('administrator')"
              >
                {{ t('layout.nav.administrator') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink v-if="!route().current('about')" :href="route('about')">
                {{ t('layout.nav.about') }}
              </ResponsiveNavLink>
              <ResponsiveNavLink :href="route('logout')" method="post" as="button">
                {{ t('layout.nav.log_out') }}
              </ResponsiveNavLink>
            </div>
          </div>
          <div v-else class="flex flex-col justify-center items-center pb-2 gap-2">
            <StyledLink
              :href="route('login')"
              v-if="!route().current('login')"
              :text="t('layout.nav.guest_login')"
            />
            <StyledLink
              :href="route('register')"
              v-if="!route().current('register')"
              :text="t('layout.nav.guest_register')"
            />
            <StyledLink
              :href="route('about')"
              v-if="!route().current('about')"
              :text="t('layout.nav.guest_about')"
            />
          </div>
        </div>
      </nav>

      <!-- SCRUM-561: payments are simulated on this server (a testing server) -- every page says so. -->
      <PaymentsSimulatedBanner />
      <!-- SCRUM-41: in the page's flow, so it never covers the help button or a chat. -->
      <EmailVerificationNotice />
      <!-- SCRUM-34d: administrators who still need two-factor sign-in. -->
      <TwoFactorRequirementNotice />
      <!-- SCRUM-485: the one-time offer to switch to the browser's language. -->
      <LocaleOfferBar />

      <!-- Page Heading -->
      <header class="bg-white shadow shrink-0" v-if="$slots.header">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" :class="filling ? 'py-3 sm:py-4' : 'py-6'">
          <slot name="header" />
        </div>
      </header>

      <!-- Page Content -->
      <!-- SCRUM-485: focusable by script only (LocaleOfferBar moves focus here once answered). -->
      <main id="main-content" tabindex="-1" class="flex-1 focus:outline-none" :class="{ 'min-h-0 flex flex-col': filling }">
        <slot />
      </main>
      
      <!-- Footer -->
      <Footer v-if="!filling" @contact-us="() => showModal('contact')" />
    </div>
  </div>

  <Alert
    :show="alertData.show"
    :type="alertData.type"
    :clickedData="alertData.data"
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

<template>
  <!-- SCRUM-590: the app's one footer -- every layout renders this, with only the links the visitor can use:
         - 'full': the signed-in app and signed-out visitors on its public pages (as before; "Get started" only to guests).
         - 'guest': the sign-in and sign-up pages -- Home, About, Privacy, Terms of service, Help and support, Contact us.
         - 'suspended': Privacy, Terms of service, Help and support, Contact us (the only pages a suspended account -- or,
           SCRUM-586, one that hasn't agreed to the terms yet -- may open).
         - 'admin': the admin area -- Privacy, Terms of service, Help and support.
       Each compact one is a single row of links and the copyright. -->
  <footer class="bg-gray-800 text-gray-300 mt-auto">
    <div v-if="variant === 'full'" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12">
      <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
        <!-- Brand Section -->
        <div class="col-span-1 md:col-span-2">
          <div class="flex items-center mb-4">
            <ApplicationLogo class="h-8 w-8 mr-3" />
            <p class="text-xl font-bold text-white">{{ t('common.app.name') }}</p>
          </div>
          <p class="text-gray-400 mb-4 max-w-md">
            {{ t('layout.footer.tagline') }}
          </p>
          <!-- SCRUM-583: the social links were placeholders that went nowhere -- gone until there are real accounts to link to. -->
        </div>

        <!-- Quick Links -->
        <nav :aria-label="t('layout.footer.quick_links')">
          <h2 class="text-white font-semibold mb-4">{{ t('layout.footer.quick_links') }}</h2>
          <ul class="space-y-2">
            <li><Link :href="route('home')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.home') }}</Link></li>
            <li><Link :href="route('about')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.about') }}</Link></li>
            <li><Link :href="route('public.therapies')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.find_therapy') }}</Link></li>
            <li v-if="!$page.props.auth?.user"><Link :href="route('register')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.get_started') }}</Link></li>
          </ul>
        </nav>

        <!-- Support -->
        <nav :aria-label="t('layout.footer.support')">
          <h2 class="text-white font-semibold mb-4">{{ t('layout.footer.support') }}</h2>
          <ul class="space-y-2">
            <li><Link :href="route('support')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.help_center') }}</Link></li>
            <li><Link :href="route('privacy')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.privacy') }}</Link></li>
            <!-- SCRUM-586 -->
            <li><Link :href="route('terms')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.terms') }}</Link></li>
            <li><button type="button" @click="$emit('contact-us')" class="text-gray-400 hover:text-white transition-colors text-left">{{ t('layout.footer.contact_us') }}</button></li>
          </ul>
        </nav>
      </div>

      <!-- Bottom Section -->
      <div class="border-t border-gray-700 mt-8 pt-8 flex flex-col md:flex-row justify-between items-center">
        <p class="text-gray-400 text-sm">{{ copyright }}</p>
        <!-- SCRUM-485: guests choose a language here; signed-in people use the profile's "Display language". -->
        <FooterLocaleSwitcher
          v-if="!$page.props.auth?.user && hasLocaleChoice($page.props.supportedLocales)"
          class="mt-4 md:mt-0"
        />
      </div>
    </div>

    <div v-else class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
      <nav :aria-label="t('layout.footer.quick_links')">
        <ul class="flex flex-wrap gap-x-4 text-sm">
          <li v-for="link in compactLinks" :key="link.key">
            <button v-if="link.contact" type="button" :class="compactLinkClass" @click="$emit('contact-us')">{{ link.label }}</button>
            <Link v-else :href="link.href" :class="compactLinkClass">{{ link.label }}</Link>
          </li>
        </ul>
      </nav>
      <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-4">
        <FooterLocaleSwitcher
          v-if="variant === 'guest' && !$page.props.auth?.user && hasLocaleChoice($page.props.supportedLocales)"
        />
        <p class="text-xs text-gray-400">{{ copyright }}</p>
      </div>
    </div>
  </footer>
</template>

<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import ApplicationLogo from '@/Components/ApplicationLogo.vue'
import FooterLocaleSwitcher from '@/Components/FooterLocaleSwitcher.vue'
import { hasLocaleChoice } from '@/Support/localeOffer'
import { t } from '@/Support/i18n'

const props = defineProps({
  variant: {
    type: String,
    default: 'full',
    validator: (value) => ['full', 'guest', 'suspended', 'admin'].includes(value),
  },
})

defineEmits(['contact-us'])

const copyright = computed(() => t('layout.footer.copyright', { year: new Date().getFullYear() }))

const compactLinks = computed(() => {
  const link = (key, href, label) => ({ key, href, label })
  const privacy = link('privacy', route('privacy'), t('layout.footer.privacy'))
  // SCRUM-586: everywhere Privacy is.
  const terms = link('terms', route('terms'), t('layout.footer.terms'))
  const help = link('help', route('support'), t('layout.footer.help_center'))
  const contact = { key: 'contact', contact: true, label: t('layout.footer.contact_us') }

  return {
    guest: [link('home', route('home'), t('layout.footer.home')), link('about', route('about'), t('layout.footer.about')), privacy, terms, help, contact],
    suspended: [privacy, terms, help, contact],
    admin: [privacy, terms, help],
  }[props.variant] ?? []
})

const compactLinkClass = 'inline-flex min-h-[44px] items-center text-gray-300 underline hover:text-white rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-400'
</script>

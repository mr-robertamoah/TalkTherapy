<template>
  <footer class="bg-gray-800 text-gray-300 mt-auto">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
      <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
        <!-- Brand Section -->
        <div class="col-span-1 md:col-span-2">
          <div class="flex items-center mb-4">
            <ApplicationLogo class="h-8 w-8 mr-3" />
            <h3 class="text-xl font-bold text-white">{{ t('common.app.name') }}</h3>
          </div>
          <p class="text-gray-400 mb-4 max-w-md">
            {{ t('layout.footer.tagline') }}
          </p>
          <!-- SCRUM-583: the social links were placeholders that went nowhere -- gone until there are real accounts to link to. -->
        </div>

        <!-- Quick Links -->
        <div>
          <h4 class="text-white font-semibold mb-4">{{ t('layout.footer.quick_links') }}</h4>
          <ul class="space-y-2">
            <li><Link href="/" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.home') }}</Link></li>
            <li><Link href="/about" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.about') }}</Link></li>
            <li><Link href="/public-therapies" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.find_therapy') }}</Link></li>
            <li><Link href="/register" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.get_started') }}</Link></li>
          </ul>
        </div>

        <!-- Support -->
        <div>
          <h4 class="text-white font-semibold mb-4">{{ t('layout.footer.support') }}</h4>
          <ul class="space-y-2">
            <li><Link :href="route('support')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.help_center') }}</Link></li>
            <li><Link :href="route('privacy')" class="text-gray-400 hover:text-white transition-colors">{{ t('layout.footer.privacy') }}</Link></li>
            <!-- SCRUM-583: "Terms of service" (layout.footer.terms) comes back with its page, SCRUM-586 -- no link to nowhere. -->
            <li><button @click="$emit('contact-us')" class="text-gray-400 hover:text-white transition-colors text-left">{{ t('layout.footer.contact_us') }}</button></li>
          </ul>
        </div>
      </div>

      <!-- Bottom Section -->
      <div class="border-t border-gray-700 mt-8 pt-8 flex flex-col md:flex-row justify-between items-center">
        <p class="text-gray-400 text-sm">
          {{ t('layout.footer.copyright', { year: new Date().getFullYear() }) }}
        </p>
        <!-- SCRUM-485: guests choose a language here; signed-in people use the profile's "Display language". -->
        <FooterLocaleSwitcher
          v-if="!$page.props.auth?.user && hasLocaleChoice($page.props.supportedLocales)"
          class="mt-4 md:mt-0"
        />
      </div>
    </div>
  </footer>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import ApplicationLogo from '@/Components/ApplicationLogo.vue'
import FooterLocaleSwitcher from '@/Components/FooterLocaleSwitcher.vue'
import { hasLocaleChoice } from '@/Support/localeOffer'
import { t } from '@/Support/i18n'

defineEmits(['contact-us'])
</script>
// SCRUM-485 (TT-9.3g): the language pickers' shared state -- the profile's "Display language" setting and the guest
// footer switcher. `save()` POSTs the selected language (switchLocale) and the page reloads in it; if it couldn't be
// saved, `failed` turns on (the picker shows common.locale.change_failed) and nothing changes.
import { ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { switchLocale } from '@/Support/i18n'

export default function useLocaleSwitch() {
    const page = usePage()

    const selected = ref(page.props.locale)
    const saving = ref(false)
    const failed = ref(false)

    async function save() {
        if (saving.value) return
        saving.value = true
        failed.value = false

        // On success the page reloads in the new language.
        if (!(await switchLocale(selected.value))) {
            failed.value = true
            saving.value = false
        }
    }

    return { selected, saving, failed, save }
}

// SCRUM-590: every page carries the app's one header and footer -- so every page under resources/js/Pages (Partials
// aside) must reach one of the shared layouts in resources/js/Layouts through its imports (directly, or through a page or
// component that does, like UnifiedTherapy -> BaseTherapyLayout -> AuthenticatedLayout). A .vue file in Pages that
// another file imports is a piece of a page (the importer is checked instead). And no page or layout keeps its own copy
// of the header or footer: each layout renders AppHeader and Footer, or wraps a layout that does. Run with
// `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'

const ROOT = new URL('../../', import.meta.url).pathname
const JS = join(ROOT, 'resources/js')
const LAYOUTS = join(JS, 'Layouts')

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return vueFiles(path)

        return name.endsWith('.vue') ? [path] : []
    })
}

// The .vue files a file imports (`@/...` or relative).
export function vueImports(source, fromFile) {
    return [...source.matchAll(/import\s+[\w{},\s*]+\s+from\s+['"]([^'"]+\.vue)['"]/g)]
        .map(([, spec]) => (spec.startsWith('@/') ? join(JS, spec.slice(2)) : resolve(dirname(fromFile), spec)))
        .filter((path) => existsSync(path))
}

function reachesLayout(file, seen = new Set()) {
    if (file.startsWith(LAYOUTS)) return true
    if (seen.has(file)) return false
    seen.add(file)

    return vueImports(readFileSync(file, 'utf8'), file).some((imported) => reachesLayout(imported, seen))
}

const allVue = vueFiles(JS)
const importedSomewhere = new Set(allVue.flatMap((file) => vueImports(readFileSync(file, 'utf8'), file)))
const pages = vueFiles(join(JS, 'Pages')).filter((file) => !file.split('/').includes('Partials') && !importedSomewhere.has(file))

describe('shared layouts (SCRUM-590)', () => {
    it('finds the pages', () => {
        assert.ok(pages.length > 50, `only ${pages.length} pages found`)
        assert.ok(pages.some((file) => file.endsWith('Pages/Privacy.vue')))
        assert.ok(pages.some((file) => file.endsWith('Pages/Therapy/Index.vue')))
    })

    it('every page uses one of the shared layouts', () => {
        const missing = pages.filter((file) => !reachesLayout(file)).map((file) => relative(ROOT, file))

        assert.deepEqual(missing, [], `Wrap these pages in a layout from resources/js/Layouts:\n${missing.join('\n')}`)
    })

    it('no page has its own footer', () => {
        const own = vueFiles(join(JS, 'Pages'))
            .filter((file) => /<footer[\s>]/.test(readFileSync(file, 'utf8')))
            .map((file) => relative(ROOT, file))

        assert.deepEqual(own, [])
    })

    it('every layout renders the shared header and footer, or wraps a layout that does', () => {
        for (const file of vueFiles(LAYOUTS)) {
            const source = readFileSync(file, 'utf8')
            const own = /<AppHeader[\s>]/.test(source) && /<Footer[\s>]/.test(source)
            const wraps = /<(AuthenticatedLayout|GuestLayout)[\s>]/.test(source)

            assert.ok(own || wraps, `${relative(ROOT, file)} has neither`)
            assert.doesNotMatch(source, /<footer[\s>]|<header[\s>]/, `${relative(ROOT, file)} has its own header or footer markup`)
        }
    })
})

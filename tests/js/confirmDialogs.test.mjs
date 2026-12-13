// SCRUM-538: every "are you sure" goes through the shared ConfirmDialog (Components/ConfirmDialog.vue, useConfirm).
// This stands in for a lint rule: no hand-made "Are you sure ..." wording, no browser confirm() and no inline
// "confirm <action>" second click left in resources/js or the English lines -- and the router visit's arguments
// inertiaAsPromise() builds (Support/confirm.js routerVisitArgs).
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { routerVisitArgs } from '../../resources/js/Support/confirm.js'

const ROOT = new URL('../../', import.meta.url).pathname

function filesUnder(dir, extensions) {
    return readdirSync(join(ROOT, dir)).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(join(ROOT, path)).isDirectory()) return filesUnder(path, extensions)

        return extensions.some((ext) => name.endsWith(ext)) ? [path] : []
    })
}

// What a hand-rolled confirmation looks like: the old wording, the browser's own dialog, and the second-click button
// ("confirm delete", "confirm withdraw", "confirm end now") of an inline two-step.
const PATTERNS = [
    { name: '"are you sure" wording', re: /\bare\s+(you\s+)?sure\b/i },
    { name: 'the browser confirm()', re: /\bwindow\.confirm\s*\(|(^|[^\w.])confirm\s*\(\s*['"`]/ },
    { name: 'an inline "confirm <action>" second click', re: />\s*confirm (delete|remove|end|withdraw|revoke|skip)\b/i },
]

describe('confirmations go through ConfirmDialog', () => {
    it('no hand-rolled confirmation is left in resources/js or lang/en', () => {
        const found = []
        for (const file of [...filesUnder('resources/js', ['.vue', '.js']), ...filesUnder('lang/en', ['.php'])]) {
            const lines = readFileSync(join(ROOT, file), 'utf8').split('\n')
            lines.forEach((line, index) => {
                // Comments may talk about the old patterns.
                if (/^\s*(\/\/|\*|<!--)/.test(line)) return
                for (const { name, re } of PATTERNS) {
                    if (re.test(line)) found.push(`${relative(ROOT, join(ROOT, file))}:${index + 1} (${name}): ${line.trim()}`)
                }
            })
        }

        assert.deepEqual(found, [], `Use ConfirmDialog / useConfirm instead:\n${found.join('\n')}`)
    })
})

describe('routerVisitArgs', () => {
    it('post, put and patch take the data as their second argument', () => {
        const options = { preserveScroll: true }
        for (const method of ['post', 'put', 'patch']) {
            assert.deepEqual(routerVisitArgs(method, '/x', { a: 1 }, options), ['/x', { a: 1 }, options])
        }
    })

    it('delete and get take (url, options): the data goes in the options, the callbacks stay options', () => {
        const onSuccess = () => {}
        for (const method of ['delete', 'get']) {
            const [url, options, extra] = routerVisitArgs(method, '/x', { a: 1 }, { preserveScroll: true, onSuccess })
            assert.equal(url, '/x')
            assert.deepEqual(options, { data: { a: 1 }, preserveScroll: true, onSuccess })
            assert.equal(extra, undefined)
        }
    })
})

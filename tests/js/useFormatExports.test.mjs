// SCRUM-514 (review B1): a component destructured `formatDuration` from useFormat() before useFormat returned it, so
// it was undefined and the session status bar threw on every render -- invisible to the build. useFormat.js needs
// Inertia and the `@` alias, so it can't be imported here; instead every `const { ... } = useFormat()` in resources/js
// is checked against the keys useFormat's returned object has, and each key against format.js's own exports.
// Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import * as format from '../../resources/js/Support/format.js'

const ROOT = new URL('../../', import.meta.url).pathname
const USE_FORMAT = join(ROOT, 'resources/js/Composables/useFormat.js')

function sourceFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return sourceFiles(path)

        return /\.(vue|js)$/.test(name) ? [path] : []
    })
}

// The keys of the object useFormat() returns (`name:` at the start of a line inside `return { ... }`).
export function returnedKeys(source) {
    const body = source.slice(source.lastIndexOf('return {'))

    return [...body.matchAll(/^\s+(\w+):/gm)].map(([, key]) => key)
}

// Every name destructured from a useFormat() call: `const { a, b: alias } = useFormat()`.
export function destructured(source) {
    return [...source.matchAll(/const\s*\{([^}]*)\}\s*=\s*useFormat\(\)/g)]
        .flatMap(([, names]) => names.split(','))
        .map((name) => name.split(':')[0].trim())
        .filter(Boolean)
}

describe('useFormat()', () => {
    const keys = returnedKeys(readFileSync(USE_FORMAT, 'utf8'))

    it('finds the returned keys and the destructured names', () => {
        assert.deepEqual(returnedKeys('export default () => {\n    return {\n        a: () => 1,\n        bb: (x) => x,\n    }\n}'), ['a', 'bb'])
        assert.deepEqual(destructured('const { formatDate, formatMoney: money } = useFormat()'), ['formatDate', 'formatMoney'])
    })

    it('returns every format.js helper a component uses through it, and the session bar\'s formatDuration', () => {
        assert.ok(keys.includes('formatDuration'))
        for (const key of keys) assert.equal(typeof format[key], 'function', `useFormat returns ${key}, which format.js doesn't export`)
    })

    it('gives every caller each name it destructures', () => {
        const missing = sourceFiles(join(ROOT, 'resources/js'))
            .flatMap((file) => destructured(readFileSync(file, 'utf8')).filter((name) => !keys.includes(name)).map((name) => `${relative(ROOT, file)}: ${name}`))

        assert.deepEqual(missing, [])
    })
})

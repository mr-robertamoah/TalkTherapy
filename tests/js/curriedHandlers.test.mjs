// SCRUM-555 (review): a curried helper used as an event handler silently does nothing. Vue compiles
// `@search="typed('search')"` to `($event) => typed('search')`, so the inner function the call returns is thrown away
// and the typed term never reaches the URL (AdminFilterBar's search/name boxes did exactly that). This stands in for a
// lint rule: no .vue file may call one of its own curried arrow functions (`const f = (a) => (b) => ...`) directly as
// a template event handler -- write `@search="(term) => f('search', term)"` instead.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'

const ROOT = new URL('../../', import.meta.url).pathname

function filesUnder(dir) {
    return readdirSync(join(ROOT, dir)).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(join(ROOT, path)).isDirectory()) return filesUnder(path)

        return name.endsWith('.vue') ? [path] : []
    })
}

// `const name = (...) => (...) =>` or `const name = x => y =>` -- a function that returns a function.
const CURRIED = /const\s+(\w+)\s*=\s*(?:\([^)]*\)|\w+)\s*=>\s*(?:\([^)]*\)|\w+)\s*=>/g

export function curriedHandlerCalls(source) {
    const names = [...source.matchAll(CURRIED)].map((match) => match[1])
    const template = source.split('<template>').slice(1).join('<template>')

    return names.flatMap((name) => [...template.matchAll(new RegExp(`(?:@|v-on:)[\\w.:-]+="\\s*${name}\\(`, 'g'))].map((match) => match[0]))
}

describe('curried event handlers', () => {
    it('finds a curried helper called as a handler, and accepts one wrapped in a handler', () => {
        const bad = "<script setup>\nconst typed = (name) => (term) => apply(name, term)\n</script>\n<template><Box @search=\"typed('search')\" /></template>"
        const good = "<script setup>\nconst typed = (name) => (term) => apply(name, term)\n</script>\n<template><Box @search=\"(term) => typed('search')(term)\" /></template>"
        assert.deepEqual(curriedHandlerCalls(bad), ['@search="typed('])
        assert.deepEqual(curriedHandlerCalls(good), [])
    })

    it('no .vue file under resources/js calls a curried helper directly as an event handler', () => {
        const offenders = filesUnder('resources/js').flatMap((path) => curriedHandlerCalls(readFileSync(join(ROOT, path), 'utf8')).map((call) => `${path}: ${call}`))
        assert.deepEqual(offenders, [])
    })

    it('the admin filter bar hands each typed term to the URL update', () => {
        const source = readFileSync(join(ROOT, 'resources/js/Components/Admin/AdminFilterBar.vue'), 'utf8')
        assert.match(source, /@search="\(term\) => typed\('search', term\)"/)
        assert.match(source, /@search="\(term\) => typed\('name', term\)"/)
        assert.match(source, /const typed = \(name, term\) => visits\.apply\(\{ \[name\]: term \}/)
    })
})

// SCRUM-480 (TT-9.3b): a warning, never a failure -- English typed straight into the template of a component that
// already uses the translations (imports @/Support/i18n or uses <LocalizedText>), so it's caught as pages are moved
// over (TT-9.3d onwards). The repo has no ESLint; this stands in for a raw-text lint rule. Admin pages stay English and
// are skipped. Run with `npm run test:js`; warnings print as test diagnostics.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const ROOT = new URL('../../', import.meta.url).pathname
const ADMIN = /^resources\/js\/(Pages\/Admin|Components\/Admin|Layouts\/AdminLayout\.vue)/

export function rawText(vueSource) {
    const start = vueSource.indexOf('<template>')
    const end = vueSource.lastIndexOf('</template>')
    if (start === -1 || end === -1) return []

    const template = vueSource.slice(start + '<template>'.length, end)
        .replace(/<!--[\s\S]*?-->/g, ' ')
        .replace(/{{[\s\S]*?}}/g, ' ')
    const found = []
    // Static text attributes a person reads or hears.
    for (const [, , value] of template.matchAll(/\s(placeholder|title|alt|aria-label)="([^"]*[A-Za-z][^"]*)"/g)) found.push(value.trim())
    // Text between tags (quoted attribute values removed first, so a `>` inside one doesn't end the tag).
    const text = template.replace(/"[^"]*"|'[^']*'/g, '""').replace(/<[^>]*>/g, '\n')
    for (const line of text.split('\n')) {
        const trimmed = line.trim()
        if (/[A-Za-z]/.test(trimmed)) found.push(trimmed)
    }

    return found
}

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return vueFiles(path)

        return name.endsWith('.vue') ? [path] : []
    })
}

const usesTranslations = (source) => /Support\/i18n['"]|<LocalizedText\b/.test(source)

describe('raw text in translated templates (warning only)', () => {
    it('finds text nodes and readable attributes, not bindings or interpolations', () => {
        const sample = `<script setup>import { t } from '@/Support/i18n'</script>
<template>
    <div class="a > b" :title="t('x.y')">
        Hello there
        <!-- a comment -->
        <input placeholder="Type here" />
        {{ t('common.locale.label') }}
        <LocalizedText k="common.locale.label" />
    </div>
</template>`
        assert.deepEqual(rawText(sample), ['Type here', 'Hello there'])
    })

    it('reports components that use the translations but still have English typed in', (t) => {
        const warnings = []
        for (const file of vueFiles(join(ROOT, 'resources/js'))) {
            const name = relative(ROOT, file)
            const source = readFileSync(file, 'utf8')
            if (ADMIN.test(name) || name.endsWith('Components/LocalizedText.vue') || !usesTranslations(source)) continue

            rawText(source).forEach((text) => warnings.push(`${name}: "${text}"`))
        }
        warnings.forEach((warning) => t.diagnostic(`warning: raw text ${warning}`))
    })
})

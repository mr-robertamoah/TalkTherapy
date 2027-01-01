// SCRUM-481 (TT-9.3c): resources/js/Support/format.js -- run with `npm run test:js`.
// The fr / ak assertions need a Node built with full ICU (the default since Node 13, and what CI uses).
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { formatDistance, parseISO } from 'date-fns'
import {
    FALLBACK_INTL_LOCALE,
    durationParts,
    formatDate,
    formatDateString,
    formatDateTime,
    formatDuration,
    formatMoney,
    formatMoneyAmount,
    formatMoneyMajor,
    parseMoneyInput,
    formatNumber,
    formatRelative,
    intlLocale,
} from '../../resources/js/Support/format.js'

const supportedLocales = [
    { code: 'en', label: 'English', intl: 'en' },
    { code: 'tw', label: 'Twi', intl: 'ak' },
    { code: 'fr', label: 'Français', intl: 'fr' },
]
const en = { locale: 'en', supportedLocales }
const fr = { locale: 'fr', supportedLocales }
const tw = { locale: 'tw', supportedLocales }

// What every page built for itself before SCRUM-481.

describe('intlLocale', () => {
    it("leaves English to the browser's default", () => {
        assert.equal(intlLocale(en), undefined)
        assert.equal(intlLocale({}), undefined)
        assert.equal(intlLocale(), undefined)
    })

    it("uses the language's Intl tag", () => {
        assert.equal(intlLocale(fr), 'fr')
        // Twi is `tw` to the app, `ak` to Intl -- Node's full ICU knows Akan.
        assert.equal(intlLocale(tw), 'ak')
    })

    it('uses the code itself without an entry', () => {
        assert.equal(intlLocale({ locale: 'fr' }), 'fr')
    })

    it("falls back to en-GH for a tag Intl can't format", () => {
        assert.equal(FALLBACK_INTL_LOCALE, 'en-GH')
        assert.equal(intlLocale({ locale: 'xx', supportedLocales: [{ code: 'xx', intl: 'qqq' }] }), 'en-GH')
        assert.equal(intlLocale({ locale: 'xx', supportedLocales: [{ code: 'xx', intl: 'not a tag!' }] }), 'en-GH')
    })
})

describe('dates in English are exactly what the pages showed before', () => {
    const iso = '2026-11-27T14:05:00Z'

    it('formatDate is toLocaleDateString()', () => {
        assert.equal(formatDate(iso, undefined, en), new Date(iso).toLocaleDateString())
        assert.equal(formatDate(iso), new Date(iso).toLocaleDateString())
        const options = { year: 'numeric', month: 'long', day: 'numeric' }
        assert.equal(formatDate(iso, options, en), new Date(iso).toLocaleDateString(undefined, options))
    })

    it('formatDateTime is toLocaleString()', () => {
        assert.equal(formatDateTime(iso, undefined, en), new Date(iso).toLocaleString())
        const options = { dateStyle: 'long', timeStyle: 'short' }
        assert.equal(formatDateTime(iso, options, en), new Date(iso).toLocaleString(undefined, options))
    })

    it('a bare date is read as new Date() reads it (UTC midnight)', () => {
        const options = { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }
        assert.equal(formatDate('2026-05-01', options, en), new Date('2026-05-01').toLocaleDateString(undefined, options))
    })

    it('takes Date objects and timestamps', () => {
        const date = new Date(iso)
        assert.equal(formatDate(date, undefined, en), date.toLocaleDateString())
        assert.equal(formatDateTime(date.getTime(), undefined, en), date.toLocaleString())
    })

    it('is empty without a valid date', () => {
        for (const value of [null, undefined, '', 'not a date']) {
            assert.equal(formatDate(value, undefined, en), '')
            assert.equal(formatDateTime(value, undefined, en), '')
        }
    })
})

describe('dates in another language', () => {
    const iso = '2026-11-27T14:05:00Z'

    it('use its Intl tag', () => {
        const options = { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }
        assert.equal(formatDate(iso, options, fr), '27 novembre 2026')
        assert.equal(formatDate(iso, options, tw), new Date(iso).toLocaleDateString('ak', options))
        assert.equal(formatDateTime(iso, { timeZone: 'UTC' }, fr), new Date(iso).toLocaleString('fr', { timeZone: 'UTC' }))
    })
})

// SCRUM-484: RequestBadge's dates (Date.toDateString before).
describe('formatDateString', () => {
    const iso = '2026-11-27T14:05:00Z'

    it('is toDateString() in English, whatever the browser', () => {
        assert.equal(formatDateString(iso, en), new Date(iso).toDateString())
        assert.equal(formatDateString(iso), new Date(iso).toDateString())
        assert.equal(formatDateString('2010-05-04', en), new Date('2010-05-04').toDateString())
    })

    it('uses the Intl tag in another language, and is empty without a valid date', () => {
        const options = { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' }
        assert.equal(formatDateString(iso, fr), new Date(iso).toLocaleDateString('fr', options))
        assert.equal(formatDateString(iso, tw), new Date(iso).toLocaleDateString('ak', options))
        for (const value of [null, undefined, '', 'not a date']) assert.equal(formatDateString(value, en), '')
    })
})

describe('formatNumber', () => {
    it('is toLocaleString() in English', () => {
        assert.equal(formatNumber(12345.5, undefined, en), (12345.5).toLocaleString())
    })

    it("uses the language's separators", () => {
        assert.equal(formatNumber(1234.5, { minimumFractionDigits: 2, useGrouping: false }, fr), '1234,50')
    })

    it('is empty without a number, like the date helpers', () => {
        for (const value of [null, undefined, '', 'abc']) {
            assert.equal(formatNumber(value, undefined, en), '')
            assert.equal(formatNumber(value, undefined, fr), '')
        }
        assert.equal(formatNumber(0, undefined, en), '0')
    })
})

describe('formatMoney', () => {
    it('shows `GHS 1,500.00` in English: code in front, two decimals, thousands grouped (SCRUM-591)', () => {
        assert.equal(formatMoney(5000, 'GHS', en), 'GHS 50.00')
        assert.equal(formatMoney(0, 'USD', en), 'USD 0.00')
        assert.equal(formatMoney(-0, 'GHS', en), 'GHS 0.00')
        assert.equal(formatMoney(-250, 'GHS', en), 'GHS -2.50')
        assert.equal(formatMoney(150000, 'GHS', en), 'GHS 1,500.00')
        assert.equal(formatMoney(123456, 'GHS', en), 'GHS 1,234.56')
        assert.equal(formatMoney(123456789, 'GHS', en), 'GHS 1,234,567.89')
        assert.equal(formatMoney(-123456789, 'GHS', en), 'GHS -1,234,567.89')
        assert.equal(formatMoney(99999, 'GHS', en), 'GHS 999.99')
        // No language given at all is English too.
        assert.equal(formatMoney(150000, 'GHS'), 'GHS 1,500.00')
    })

    it("uses the language's separators, code in front", () => {
        assert.equal(formatMoney(5000, 'GHS', fr), 'GHS 50,00')
        assert.match(formatMoney(123456, 'GHS', fr), /^GHS 1[\s\u202f\u00a0]234,56$/)
        assert.equal(formatMoney(-0, 'GHS', fr), 'GHS 0,00')
        assert.match(formatMoney(-250, 'GHS', fr), /^GHS [-−]2,50$/)
    })

    it('shows a non-number as NaN in every language, never as zero', () => {
        assert.equal(formatMoney('abc', 'GHS', en), 'GHS NaN')
        assert.equal(formatMoney('abc', 'GHS', fr), 'GHS NaN')
    })
})

describe('formatMoneyAmount and formatMoneyMajor (SCRUM-591)', () => {
    it('the number alone, as formatMoney shows it', () => {
        assert.equal(formatMoneyAmount(150000, en), '1,500.00')
        assert.equal(formatMoneyAmount(5, en), '0.05')
        assert.equal(formatMoneyAmount(150000), '1,500.00')
    })

    it('an amount in major units reads the same as its minor-unit twin', () => {
        assert.equal(formatMoneyMajor(1500, 'GHS', en), 'GHS 1,500.00')
        assert.equal(formatMoneyMajor('1500.5', 'GHS', en), 'GHS 1,500.50')
        assert.equal(formatMoneyMajor('50.00', 'USD', en), 'USD 50.00')
        assert.equal(formatMoneyMajor(0.1 + 0.2, 'GHS', en), 'GHS 0.30')
        // Review: no amount is the dash, never "GHS NaN".
        assert.equal(formatMoneyMajor(null, 'GHS', en), '--')
        assert.equal(formatMoneyMajor('', 'GHS', en), '--')
        assert.equal(formatMoneyMajor('abc', 'GHS', en), '--')
    })
})

describe('parseMoneyInput (SCRUM-591)', () => {
    it('reads "1,500" as 1500, the same amount -- a number, as the old number fields sent', () => {
        assert.equal(parseMoneyInput('1,500'), 1500)
        assert.equal(parseMoneyInput('1500'), 1500)
        assert.equal(parseMoneyInput(' 1,234,567.50 '), 1234567.5)
        assert.equal(parseMoneyInput('12,000.'), 12000)
        assert.equal(parseMoneyInput('0.5'), 0.5)
    })

    it('leaves anything that is not a plain or grouped number as typed, for validation to refuse', () => {
        assert.equal(parseMoneyInput('1,5'), '1,5')
        assert.equal(parseMoneyInput('15,00'), '15,00')
        assert.equal(parseMoneyInput('abc'), 'abc')
        assert.equal(parseMoneyInput(''), '')
        assert.equal(parseMoneyInput(1500), 1500)
        assert.equal(parseMoneyInput(null), null)
    })
})

describe('formatRelative', () => {
    const now = new Date('2026-11-27T12:00:00Z')

    it("keeps date-fns' wording in English", () => {
        for (const value of ['2026-11-27T11:59:30Z', '2026-11-27T09:00:00Z', '2026-11-20T12:00:00Z', '2025-01-01T00:00:00Z', '2026-11-28T12:00:00Z']) {
            assert.equal(formatRelative(value, en, now), formatDistance(parseISO(value), now, { addSuffix: true }))
        }
        assert.equal(formatRelative('2026-11-27T09:00:00Z', en, now), 'about 3 hours ago')
        assert.equal(formatRelative('2026-11-27T09:00:00Z', {}, now), 'about 3 hours ago')
    })

    it('uses Intl.RelativeTimeFormat in another language, in the largest whole unit', () => {
        const rtf = new Intl.RelativeTimeFormat('fr', { numeric: 'auto' })
        assert.equal(formatRelative('2026-11-27T09:00:00Z', fr, now), rtf.format(-3, 'hour'))
        assert.equal(formatRelative('2026-11-27T11:59:30Z', fr, now), rtf.format(-30, 'second'))
        assert.equal(formatRelative('2026-11-27T11:15:00Z', fr, now), rtf.format(-45, 'minute'))
        assert.equal(formatRelative('2026-11-20T12:00:00Z', fr, now), rtf.format(-7, 'day'))
        assert.equal(formatRelative('2026-11-26T12:00:00Z', fr, now), 'hier')
        assert.equal(formatRelative('2026-11-29T12:00:00Z', fr, now), rtf.format(2, 'day'))
        assert.equal(formatRelative('2025-11-01T00:00:00Z', fr, now), rtf.format(-1, 'year'))
    })

    it('counts whole units, never rounding up into the next', () => {
        const rtf = new Intl.RelativeTimeFormat('fr', { numeric: 'auto' })
        assert.equal(formatRelative('2026-11-27T10:24:00Z', fr, now), rtf.format(-1, 'hour'))
        assert.equal(formatRelative('2026-11-27T11:59:00.400Z', fr, now), rtf.format(-59, 'second'))
    })

    it('is empty without a valid date', () => {
        assert.equal(formatRelative(null, en, now), '')
        assert.equal(formatRelative('nope', fr, now), '')
    })
})

// SCRUM-514: the session status bar's timer -- it showed "-40906 minutes beyond end time".
describe('durationParts', () => {
    it('counts minutes under an hour, hours and their minutes under a day, then whole days', () => {
        assert.deepEqual(durationParts(12), [{ value: 12, unit: 'minute' }])
        assert.deepEqual(durationParts(59), [{ value: 59, unit: 'minute' }])
        assert.deepEqual(durationParts(60), [{ value: 1, unit: 'hour' }])
        assert.deepEqual(durationParts(119), [{ value: 1, unit: 'hour' }, { value: 59, unit: 'minute' }])
        assert.deepEqual(durationParts(23 * 60 + 59), [{ value: 23, unit: 'hour' }, { value: 59, unit: 'minute' }])
        assert.deepEqual(durationParts(24 * 60), [{ value: 1, unit: 'day' }])
        assert.deepEqual(durationParts(3000), [{ value: 2, unit: 'day' }])
    })

    it('is never negative, and never zero', () => {
        assert.deepEqual(durationParts(-5), [{ value: 5, unit: 'minute' }])
        assert.deepEqual(durationParts(-40906), [{ value: 28, unit: 'day' }])
        assert.deepEqual(durationParts(0), [{ value: 1, unit: 'minute' }])
        assert.deepEqual(durationParts(0.4), [{ value: 1, unit: 'minute' }])
        assert.deepEqual(durationParts(NaN), [{ value: 1, unit: 'minute' }])
        assert.deepEqual(durationParts(undefined), [{ value: 1, unit: 'minute' }])
    })
})

describe('formatDuration', () => {
    it('reads as short English units in English, whatever the browser', () => {
        assert.equal(formatDuration(12, en), '12 min')
        assert.equal(formatDuration(90), '1 hr 30 min')
        assert.equal(formatDuration(119, en), '1 hr 59 min')
        assert.equal(formatDuration(120, en), '2 hr')
        assert.equal(formatDuration(3 * 24 * 60, en), '3 days')
        assert.equal(formatDuration(24 * 60, en), '1 day')
        assert.equal(formatDuration(-40906, en), '28 days')
    })

    it("uses another language's own units", () => {
        const unit = (value, name) => new Intl.NumberFormat('fr', { style: 'unit', unit: name, unitDisplay: 'short' }).format(value)
        assert.equal(formatDuration(12, fr), unit(12, 'minute'))
        assert.equal(formatDuration(150, fr), `${unit(2, 'hour')} ${unit(30, 'minute')}`)
        assert.equal(formatDuration(3000, fr), unit(2, 'day'))
    })

    it('never shows a minus sign', () => {
        for (const minutes of [-1, -59, -61, -1441, -40906]) assert.doesNotMatch(formatDuration(minutes, en), /-|−/)
    })
})

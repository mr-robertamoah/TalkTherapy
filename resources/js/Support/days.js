// A local calendar day as 'YYYY-MM-DD' (the browser's timezone), for grouping things by the day they fall on. Takes a
// Date or anything `new Date()` reads; null for an invalid date. Shared by the calendar agenda (calendarAgenda.js) and
// "My sessions" (mySessions.js).
export function localDayKey(value) {
    const date = value instanceof Date ? value : new Date(value)
    if (Number.isNaN(date.getTime())) return null

    const pad = (n) => String(n).padStart(2, '0')

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

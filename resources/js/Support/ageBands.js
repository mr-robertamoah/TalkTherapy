// SCRUM-577: how an admin screen labels someone's age band (User::ageBand(): `adult`, `minor` or `no_dob`) -- the
// people picker's chips (AdminPersonSummary) and the Guardianships list. Never a date of birth.
export const AGE_BANDS = {
    adult: { label: 'Adult', tone: 'gray' },
    minor: { label: 'Under 18', tone: 'amber' },
    no_dob: { label: 'No date of birth', tone: 'red' },
}

export const ageBand = (band) => AGE_BANDS[band] ?? AGE_BANDS.no_dob

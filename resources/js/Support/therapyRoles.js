// SCRUM-602 (review): who the viewer is on a therapy or group page -- pure, so it runs in Node tests. A guest (no id)
// and a masked person (a null id: anonymous, or "Member" to an outsider) never match anyone: `undefined == null` is
// true in JavaScript, which made a guest viewing a public group created by a client its "creator".

// The creator of a group (a client, or a counsellor's own account), or a 1:1 therapy's client.
export function isTherapyCreator({ therapyType, therapy, userId }) {
    if (!userId || !therapy) return false

    if (therapyType === 'group') {
        const addedby = therapy.addedby
        if (!addedby) return false

        return (addedby.isUser && addedby.id != null && userId == addedby.id)
            || (addedby.isCounsellor && addedby.userId != null && userId == addedby.userId)
    }

    return therapy.user?.id != null && userId == therapy.user.id
}

// One of its counsellors.
export function isTherapyCounsellor({ therapyType, therapy, userId }) {
    if (!userId || !therapy) return false

    if (therapyType === 'group') {
        return (therapy.counsellors ?? []).some((c) => c?.userId != null && c.userId == userId)
    }

    return therapy.counsellor?.userId != null && userId == therapy.counsellor.userId
}

// SCRUM-539 (browser QA): resources/js/Composables/followServerItem.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { nextTick, ref } from 'vue'
import { followServerItem } from '../../resources/js/Composables/followServerItem.js'

describe('followServerItem', () => {
    it("copies the server's item at once and whenever the server's copy changes, then runs onSet", async () => {
        const props = ref({ activeSession: { id: 1, status: 'IN_SESSION' } })
        const active = ref(null)
        const seen = []

        followServerItem(() => props.value.activeSession, active, (item) => seen.push(item.id))
        assert.deepEqual(active.value, { id: 1, status: 'IN_SESSION' })

        props.value = { activeSession: { id: 2, status: 'PENDING' } }
        await nextTick()
        assert.equal(active.value.id, 2)
        assert.deepEqual(seen, [1, 2])
    })

    it('leaves the local item alone when the server sends none', async () => {
        const props = ref({ activeSession: null })
        const active = ref({ id: 9 })

        followServerItem(() => props.value.activeSession, active)
        props.value = { activeSession: { status: 'PENDING' } }
        await nextTick()

        assert.deepEqual(active.value, { id: 9 })
    })

    // The bug: onSet (startTimer) read the timer and the local session; ending the session flipped the timer, which
    // re-ran the copy and put the stale HELD_CONFIRMATION prop back over the HELD answer -- "End session" never went.
    it("never puts the stale server copy back over the page's own update, whatever onSet reads", async () => {
        const props = ref({ activeSession: { id: 1, status: 'HELD_CONFIRMATION', viewerConfirms: true } })
        const active = ref(null)
        const timerSet = ref(false)
        const startTimer = () => {
            if (timerSet.value) return
            void active.value?.status
            timerSet.value = true
        }

        followServerItem(() => props.value.activeSession, active, startTimer)

        // The viewer confirms the end: the page takes the server's answer, and stops timing a finished session.
        active.value = { id: 1, status: 'HELD', viewerConfirms: null }
        timerSet.value = false
        await nextTick()
        await nextTick()

        assert.equal(active.value.status, 'HELD')
    })
})

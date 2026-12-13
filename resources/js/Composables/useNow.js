// SCRUM-514: one wall clock for everything that counts a session's time on a page -- the session status bars and the
// session action gates (Support/sessionStatus.js) read the same `now`, so a bar and the actions it offers never
// disagree. One shared ref, ticking every 15 seconds while anything uses it; each user stops its share on unmount.
import { getCurrentInstance, onBeforeUnmount, readonly, ref } from 'vue'

const TICK_MS = 15000
const now = ref(Date.now())
let users = 0
let timer = null

export default function useNow() {
    if (users++ === 0) {
        now.value = Date.now()
        timer = setInterval(() => { now.value = Date.now() }, TICK_MS)
    }

    if (getCurrentInstance()) {
        onBeforeUnmount(() => {
            if (--users === 0) {
                clearInterval(timer)
                timer = null
            }
        })
    }

    return readonly(now)
}

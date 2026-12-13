// SCRUM-516 (UI-7): what a key press in the chat message box (Components/ChatComposer.vue) does. Pure, so the Node tests
// (tests/js/chatComposer.test.mjs) can cover it without a browser.
//
// - Enter sends, Shift+Enter (or Alt+Enter) starts a new line -- the default. A person can choose instead (Preferences,
//   users.settings.chat_enter = 'newline', SCRUM-516 follow-up) that Enter starts a new line; then the Send button, or
//   Ctrl+Enter (Cmd+Enter on a Mac), sends. Ctrl/Cmd+Enter sends in either mode.
// - Never while an input method (IME) is composing -- that Enter picks a candidate (Japanese, Chinese, Korean...).
//   Safari reports such a keydown as keyCode 229 without setting isComposing, so both are checked.
// - Enter in an empty box (no text, no files) does nothing: no stray blank line, nothing sent.
// - Escape cancels an edit or a reply in progress; otherwise it is left alone (a dialog above may want it).

export const KEY_ACTION = Object.freeze({
    SEND: 'send',
    // Swallow the key: Enter with nothing to send.
    BLOCK: 'block',
    CANCEL: 'cancel',
    // Let the browser do its usual thing (type the character, add the new line).
    DEFAULT: 'default',
})

// The saved choice ('send' | 'newline'); anything else, or nothing, is the default: Enter sends.
export const CHAT_ENTER = Object.freeze({ SEND: 'send', NEWLINE: 'newline' })

export function enterSendsFor(settings) {
    return settings?.chat_enter !== CHAT_ENTER.NEWLINE
}

// The send shortcut's modifier for the hint: Cmd on Apple devices, Ctrl elsewhere.
export function sendModifierLabel(platform = '') {
    return /Mac|iPhone|iPad|iPod/i.test(platform || '') ? 'Cmd' : 'Ctrl'
}

export function isComposingKey(event) {
    return !!event?.isComposing || event?.keyCode === 229
}

export function composerKeyAction(event, { hasMessage = false, editing = false, replying = false, enterSends = true } = {}) {
    if (!event || isComposingKey(event)) return KEY_ACTION.DEFAULT

    if (event.key === 'Escape') return editing || replying ? KEY_ACTION.CANCEL : KEY_ACTION.DEFAULT

    if (event.key !== 'Enter' || event.shiftKey || event.altKey) return KEY_ACTION.DEFAULT

    // An empty box never takes Enter, in either mode: no stray blank line, nothing sent.
    if (!hasMessage) return KEY_ACTION.BLOCK

    if (event.ctrlKey || event.metaKey) return KEY_ACTION.SEND

    return enterSends ? KEY_ACTION.SEND : KEY_ACTION.DEFAULT
}

export function shouldSendOnKeydown(event, state = {}) {
    return composerKeyAction(event, state) === KEY_ACTION.SEND
}

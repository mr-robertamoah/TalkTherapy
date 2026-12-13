// SCRUM-516: resources/js/Support/chatComposer.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { CHAT_ENTER, KEY_ACTION, composerKeyAction, enterSendsFor, isComposingKey, sendModifierLabel, shouldSendOnKeydown } from '../../resources/js/Support/chatComposer.js'

const enter = (extra = {}) => ({ key: 'Enter', shiftKey: false, altKey: false, isComposing: false, keyCode: 13, ...extra })

describe('composerKeyAction', () => {
    it('sends on Enter when there is something to send', () => {
        assert.equal(composerKeyAction(enter(), { hasMessage: true }), KEY_ACTION.SEND)
        assert.equal(shouldSendOnKeydown(enter(), { hasMessage: true }), true)
    })

    it('swallows Enter in an empty box -- nothing sent, no blank line', () => {
        assert.equal(composerKeyAction(enter(), { hasMessage: false }), KEY_ACTION.BLOCK)
        assert.equal(composerKeyAction(enter()), KEY_ACTION.BLOCK)
        assert.equal(shouldSendOnKeydown(enter(), { hasMessage: false }), false)
    })

    it('leaves Shift+Enter and Alt+Enter to add a new line', () => {
        assert.equal(composerKeyAction(enter({ shiftKey: true }), { hasMessage: true }), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(enter({ altKey: true }), { hasMessage: true }), KEY_ACTION.DEFAULT)
        assert.equal(shouldSendOnKeydown(enter({ shiftKey: true }), { hasMessage: true }), false)
    })

    it('never sends while an input method is composing (isComposing, or Safari\'s keyCode 229)', () => {
        assert.equal(composerKeyAction(enter({ isComposing: true }), { hasMessage: true }), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(enter({ keyCode: 229 }), { hasMessage: true }), KEY_ACTION.DEFAULT)
        assert.equal(shouldSendOnKeydown(enter({ isComposing: true }), { hasMessage: true }), false)
    })

    it('cancels an edit or a reply on Escape, and otherwise leaves Escape alone', () => {
        const esc = { key: 'Escape' }
        assert.equal(composerKeyAction(esc, { editing: true }), KEY_ACTION.CANCEL)
        assert.equal(composerKeyAction(esc, { replying: true }), KEY_ACTION.CANCEL)
        assert.equal(composerKeyAction(esc, { hasMessage: true }), KEY_ACTION.DEFAULT)
    })

    it('ignores every other key, and a missing event', () => {
        assert.equal(composerKeyAction({ key: 'a' }, { hasMessage: true }), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(null, { hasMessage: true }), KEY_ACTION.DEFAULT)
    })
})

describe('composerKeyAction -- Enter sends (the default) also sends on Ctrl/Cmd+Enter', () => {
    it('sends on Ctrl+Enter and Cmd+Enter, and blocks them in an empty box', () => {
        assert.equal(composerKeyAction(enter({ ctrlKey: true }), { hasMessage: true }), KEY_ACTION.SEND)
        assert.equal(composerKeyAction(enter({ metaKey: true }), { hasMessage: true, enterSends: true }), KEY_ACTION.SEND)
        assert.equal(composerKeyAction(enter({ ctrlKey: true }), { hasMessage: false }), KEY_ACTION.BLOCK)
    })
})

describe('composerKeyAction -- "Enter adds a new line" (enterSends: false)', () => {
    const state = (extra = {}) => ({ hasMessage: true, enterSends: false, ...extra })

    it('leaves Enter to add a new line', () => {
        assert.equal(composerKeyAction(enter(), state()), KEY_ACTION.DEFAULT)
        assert.equal(shouldSendOnKeydown(enter(), state()), false)
    })

    it('sends on Ctrl+Enter and Cmd+Enter', () => {
        assert.equal(composerKeyAction(enter({ ctrlKey: true }), state()), KEY_ACTION.SEND)
        assert.equal(composerKeyAction(enter({ metaKey: true }), state()), KEY_ACTION.SEND)
        assert.equal(shouldSendOnKeydown(enter({ ctrlKey: true }), state()), true)
    })

    it('leaves Shift+Enter and Alt+Enter alone too', () => {
        assert.equal(composerKeyAction(enter({ shiftKey: true }), state()), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(enter({ altKey: true }), state()), KEY_ACTION.DEFAULT)
    })

    it('blocks Enter and Ctrl/Cmd+Enter in an empty box', () => {
        assert.equal(composerKeyAction(enter(), state({ hasMessage: false })), KEY_ACTION.BLOCK)
        assert.equal(composerKeyAction(enter({ ctrlKey: true }), state({ hasMessage: false })), KEY_ACTION.BLOCK)
        assert.equal(composerKeyAction(enter({ metaKey: true }), state({ hasMessage: false })), KEY_ACTION.BLOCK)
    })

    it('never sends while an input method is composing, even with Ctrl/Cmd', () => {
        assert.equal(composerKeyAction(enter({ isComposing: true, ctrlKey: true }), state()), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(enter({ keyCode: 229, metaKey: true }), state()), KEY_ACTION.DEFAULT)
        assert.equal(composerKeyAction(enter({ isComposing: true }), state({ hasMessage: false })), KEY_ACTION.DEFAULT)
    })

    it('still cancels an edit or a reply on Escape', () => {
        assert.equal(composerKeyAction({ key: 'Escape' }, state({ editing: true })), KEY_ACTION.CANCEL)
        assert.equal(composerKeyAction({ key: 'Escape' }, state({ replying: true })), KEY_ACTION.CANCEL)
    })
})

describe('enterSendsFor', () => {
    it('is false only for the saved "newline" choice', () => {
        assert.equal(enterSendsFor({ chat_enter: CHAT_ENTER.NEWLINE }), false)
        assert.equal(enterSendsFor({ chat_enter: CHAT_ENTER.SEND }), true)
        assert.equal(enterSendsFor({ anonymous: true }), true)
        assert.equal(enterSendsFor({ chat_enter: 'something else' }), true)
        assert.equal(enterSendsFor(null), true)
        assert.equal(enterSendsFor(undefined), true)
    })
})

describe('sendModifierLabel', () => {
    it('is Cmd on Apple platforms and Ctrl elsewhere', () => {
        assert.equal(sendModifierLabel('MacIntel'), 'Cmd')
        assert.equal(sendModifierLabel('iPhone'), 'Cmd')
        assert.equal(sendModifierLabel('Win32'), 'Ctrl')
        assert.equal(sendModifierLabel('Linux x86_64'), 'Ctrl')
        assert.equal(sendModifierLabel(''), 'Ctrl')
        assert.equal(sendModifierLabel(undefined), 'Ctrl')
    })
})

describe('isComposingKey', () => {
    it('is true for either composition signal only', () => {
        assert.equal(isComposingKey({ isComposing: true }), true)
        assert.equal(isComposingKey({ keyCode: 229 }), true)
        assert.equal(isComposingKey(enter()), false)
        assert.equal(isComposingKey(undefined), false)
    })
})

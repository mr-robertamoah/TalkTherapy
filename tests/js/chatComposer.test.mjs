// SCRUM-516: resources/js/Support/chatComposer.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { KEY_ACTION, composerKeyAction, isComposingKey, shouldSendOnKeydown } from '../../resources/js/Support/chatComposer.js'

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

describe('isComposingKey', () => {
    it('is true for either composition signal only', () => {
        assert.equal(isComposingKey({ isComposing: true }), true)
        assert.equal(isComposingKey({ keyCode: 229 }), true)
        assert.equal(isComposingKey(enter()), false)
        assert.equal(isComposingKey(undefined), false)
    })
})

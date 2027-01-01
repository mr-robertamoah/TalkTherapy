// SCRUM-602 (review): resources/js/Support/therapyRoles.js -- a guest or a masked id is never a therapy's creator or
// counsellor. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { isTherapyCounsellor, isTherapyCreator } from '../../resources/js/Support/therapyRoles.js'

const memberView = { id: null, fullName: 'Member', isUser: true }

describe('isTherapyCreator', () => {
    it('a guest is never the creator of a public group shown as "Member"', () => {
        assert.equal(isTherapyCreator({ therapyType: 'group', therapy: { addedby: memberView }, userId: undefined }), false)
        assert.equal(isTherapyCreator({ therapyType: 'group', therapy: { addedby: memberView }, userId: null }), false)
    })

    it('a guest is never the client of a therapy shown as "Member"', () => {
        assert.equal(isTherapyCreator({ therapyType: 'individual', therapy: { user: memberView }, userId: undefined }), false)
    })

    it('the real creator or client still is', () => {
        assert.equal(isTherapyCreator({ therapyType: 'group', therapy: { addedby: { id: 7, isUser: true } }, userId: 7 }), true)
        assert.equal(isTherapyCreator({ therapyType: 'group', therapy: { addedby: { id: 3, userId: 9, isCounsellor: true } }, userId: 9 }), true)
        assert.equal(isTherapyCreator({ therapyType: 'individual', therapy: { user: { id: 5 } }, userId: 5 }), true)
        assert.equal(isTherapyCreator({ therapyType: 'individual', therapy: { user: { id: 5 } }, userId: 6 }), false)
    })
})

describe('isTherapyCounsellor', () => {
    it('a guest never matches a counsellor', () => {
        assert.equal(isTherapyCounsellor({ therapyType: 'group', therapy: { counsellors: [{ userId: null }] }, userId: undefined }), false)
        assert.equal(isTherapyCounsellor({ therapyType: 'individual', therapy: { counsellor: null }, userId: undefined }), false)
    })

    it('a counsellor of it does', () => {
        assert.equal(isTherapyCounsellor({ therapyType: 'group', therapy: { counsellors: [{ userId: 4 }] }, userId: 4 }), true)
        assert.equal(isTherapyCounsellor({ therapyType: 'individual', therapy: { counsellor: { userId: 4 } }, userId: 4 }), true)
    })
})

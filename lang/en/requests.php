<?php

// SCRUM-484 (TT-9.3f): the Requests dialog (the nav's "Requests", resources/js/Components/RequestModal.vue) and each
// request in it (RequestBadge.vue, also on the counsellor dashboard and the admin queue).
//
// A request's line comes in two forms: `_pending` while it waits ("You have sent ..."), the plain one once answered
// ("You sent ..."). `from` lines are for the one who sent it, `to` lines for the one it was sent to. :name / :for_type /
// :party / :client / :therapy are names and kinds as the server sends them.
return [
    'status' => [
        'pending' => 'Pending',
        'accepted' => 'Accepted',
        'rejected' => 'Rejected',
        'closed' => 'Closed',
    ],
    'modal' => [
        'title' => 'User Requests',
        'loading' => [
            'pending' => 'Loading pending requests...',
            'accepted' => 'Loading accepted requests...',
            'rejected' => 'Loading rejected requests...',
            'closed' => 'Loading closed requests...',
        ],
        'empty' => [
            'pending' => 'No pending requests',
            'accepted' => 'No accepted requests',
            'rejected' => 'No rejected requests',
            'closed' => 'No closed requests',
        ],
        'more_title' => 'get more requests',
    ],
    'badge' => [
        'discussion' => [
            'from_pending' => 'You have sent a request inviting counsellor for a discussion in a :for_type.',
            'from' => 'You sent a request inviting counsellor for a discussion in a :for_type.',
            'to_pending' => 'You have received a request to take part in a discussion for a :for_type.',
            'to' => 'You received a request to take part in a discussion for a :for_type.',
        ],
        'guardianship' => [
            'from_pending' => 'You have sent a guardianship request.',
            'from' => 'You sent a guardianship request.',
            'to_pending' => 'You have received a guardianship request.',
            'to' => 'You received a guardianship request.',
        ],
        'counsellor' => [
            'from_pending' => 'You have sent a counsellor verification request.',
            'from' => 'You sent a counsellor verification request.',
            'to_pending' => 'You have received a counsellor verification request.',
            'to' => 'You received a counsellor verification request.',
        ],
        'therapy' => [
            'from_pending' => 'You have sent an assistance request for therapy with name: :name.',
            'from' => 'You sent an assistance request for therapy with name: :name.',
            'to_pending' => 'You have received an assistance request for therapy with name: :name.',
            'to' => 'You received an assistance request for therapy with name: :name.',
        ],
        // SCRUM-499: a counsellor's offer on a therapy that isn't public -- its name isn't shown. SCRUM-501: worded as the
        // offer it always is (the private group lines' wording), now that private therapies can be open to offers.
        'therapy_private' => [
            'from_pending' => 'You have offered to help with a private therapy.',
            'from' => 'You offered to help with a private therapy.',
            'to_pending' => 'A counsellor has offered to help with a private therapy.',
            'to' => 'A counsellor offered to help with a private therapy.',
        ],
        // A counsellor's offer to help a group therapy, or its creator's invitation to a counsellor.
        'group_therapy' => [
            'offer_from_pending' => 'You have offered to help with the group therapy: :name.',
            'offer_from' => 'You offered to help with the group therapy: :name.',
            'offer_to_pending' => 'A counsellor has offered to help with your group therapy: :name.',
            'offer_to' => 'A counsellor offered to help with your group therapy: :name.',
            // SCRUM-499: the same offer on a group that isn't public -- its name isn't shown.
            'offer_private_from_pending' => 'You have offered to help with a private group therapy.',
            'offer_private_from' => 'You offered to help with a private group therapy.',
            'offer_private_to_pending' => 'A counsellor has offered to help with a private group therapy.',
            'offer_private_to' => 'A counsellor offered to help with a private group therapy.',
            'invite_from_pending' => 'You have invited a counsellor to the group therapy: :name.',
            'invite_from' => 'You invited a counsellor to the group therapy: :name.',
            'invite_to_pending' => 'You have been invited to help with the group therapy: :name.',
            'invite_to' => 'You been invited to help with the group therapy: :name.',
        ],
        'group_therapy_membership' => [
            'from_pending' => 'You have requested to join the group therapy ":name".',
            'from' => 'You requested to join the group therapy ":name".',
            'to_pending' => 'You have received a request to join your group therapy ":name".',
            'to' => 'You received a request to join your group therapy ":name".',
        ],
        'organization_counsellor_invite' => [
            'from_pending' => 'You have invited a counsellor to affiliate with your organization.',
            'from' => 'You invited a counsellor to affiliate with your organization.',
            'to_pending' => 'You have been invited to affiliate as a counsellor with an organization.',
            'to' => 'You been invited to affiliate as a counsellor with an organization.',
        ],
        'organization_counsellor_application' => [
            'from_pending' => 'You have applied to affiliate with an organization as a counsellor.',
            'from' => 'You applied to affiliate with an organization as a counsellor.',
            'to_pending' => 'You have received an application to affiliate as a counsellor with your organization.',
            'to' => 'You received an application to affiliate as a counsellor with your organization.',
        ],
        'organization_member_invite' => [
            'from_pending' => 'You have invited a member to join your organization.',
            'from' => 'You invited a member to join your organization.',
            'to_pending' => 'You have been invited to join an organization as a member.',
            'to' => 'You been invited to join an organization as a member.',
        ],
        'organization_member_application' => [
            'from_pending' => 'You have applied to join an organization as a member.',
            'from' => 'You applied to join an organization as a member.',
            'to_pending' => 'You have received an application to join your organization as a member.',
            'to' => 'You received an application to join your organization as a member.',
        ],
        'organization_compensation_change' => 'A compensation negotiation for an organization affiliation is in progress.',
        'dob_change' => [
            'from_pending' => 'You have requested a date-of-birth change for :party.',
            'from' => 'You requested a date-of-birth change for :party.',
            'to_pending' => 'You have received a request to approve a date-of-birth change for :party.',
            'to' => 'You received a request to approve a date-of-birth change for :party.',
        ],
        'age_verification' => [
            'from_pending' => 'You have submitted an age-verification statement for review.',
            'from' => 'You submitted an age-verification statement for review.',
            'to_pending' => 'You have received an age-verification submission to review.',
            'to' => 'You received an age-verification submission to review.',
        ],
        'organization' => [
            'from_pending' => 'You have sent an organisation verification request.',
            'from' => 'You sent an organisation verification request.',
            'to' => ':name has asked to be verified as an organisation.',
            'to_unnamed' => 'An organisation has asked to be verified as an organisation.',
        ],
        'refund' => [
            'from_pending' => 'You have asked for a refund.',
            'from' => 'You asked for a refund.',
            'to' => ':party has asked for a refund.',
            'to_amount' => ':party has asked for a refund of :amount.',
        ],
        // :client and :therapy fall back to the `your_client` / `a_client` / `a_therapy` lines below.
        'safeguarding_exception' => [
            'involved' => "A counsellor has asked for a safeguarding exception for a client you are involved with, so you can't see or decide it.",
            'from_pending' => 'You have asked for a safeguarding exception for :client in ":therapy".',
            'from' => 'You asked for a safeguarding exception for :client in ":therapy".',
            'to' => 'A counsellor has asked for a safeguarding exception for :client in ":therapy".',
            'your_client' => 'your client',
            'a_client' => 'a client',
            'a_therapy' => 'a therapy',
        ],
        // :month is e.g. "October 2026".
        'counsellor_recognition' => "You've been recognised as a Counsellor of the month. Agree to be featured publicly?",
        'counsellor_recognition_month' => "You've been recognised as a Counsellor of the month for :month. Agree to be featured publicly?",
        // Under the request's line once it's answered.
        'outcome' => [
            'waiting_review' => 'It is waiting for review.',
            'accepted_from' => 'Your request has been accepted.',
            'accepted_to' => 'You accepted the request.',
            'rejected_from' => 'Your request has been rejected.',
            'rejected_to' => 'You rejected the request.',
            'closed' => 'This request was closed: it is no longer needed.',
        ],
        'party_deleted' => 'deleted',
        'view_therapy' => 'view therapy',
        'dob_proposed' => 'proposed: :proposed (currently: :current)',
        'dob_attested' => 'dob attested: :date',
        'view_document' => 'view submitted document',
        'proposed_end' => 'proposed end: :date',
        'to_party' => 'to: :party',
        'to_super_admin' => 'to: the super administrator',
        'to_any_admin' => 'to: any admin',
        'from_party' => 'from: :party',
        'responding' => 'responding to request',
        'accept' => 'accept',
        'reject' => 'reject',
        'responded' => 'You have successfully responded to the request.',
        'responded_therapy' => 'Your response was successful, but another counsellor may have already accepted to assist.',
        // SCRUM-513: a rejected request's reason, as the one who rejected it gave it.
        'rejection_reason' => 'Reason: :reason',
        // SCRUM-526: an organisation's verification is decided on its admin page.
        'review_organization' => 'Review organisation',
        // SCRUM-513: the confirmation before rejecting (or approving a refund).
        'confirm' => [
            'reject_title' => 'Reject this request?',
            'reject' => "The request is rejected and can't be answered again. Whoever sent it will see the rejection in their requests.",
            'reject_with_reason' => "The request is rejected and can't be answered again. Whoever sent it will see the rejection and your reason in their requests.",
            'reject_refund' => "The refund is declined -- no money is returned, and it can't be answered again. The client is notified, with your reason.",
            'reason_optional' => 'Reason (optional) -- they will see it',
            'reason_required' => 'Reason -- they will see it',
            'approve_refund_title' => 'Approve this refund?',
            'approve_refund' => "Approving starts a full refund of the payment to the client. This can't be undone.",
            'approve_reason' => 'Reason for approving (kept on record)',
            'approve' => 'approve refund',
        ],
    ],
];

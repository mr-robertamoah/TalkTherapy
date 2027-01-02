<?php

// SCRUM-530 / SCRUM-534: the payment history pages -- a client's own payments (/payments) and a guardian's read-only
// view of a minor ward's (/guardian/wards/{ward}/payments), which share one list (PaymentHistoryList.vue). What a row
// was for comes from the server (PaymentSubjectLabel) and is never a therapy's or session's own name.
return [
    'page' => [
        'title' => 'Your payments',
        // SCRUM-621 (SCRUM-593): a ward's list has the payments a guardian made for them; a guardian's, what they paid for a ward.
        'intro' => 'Payments you made, and payments made for you, newest first. A refund is shown under the payment it belongs to.',
    ],
    'ward' => [
        'title' => ':name\'s payments',
        'intro' => 'A read-only view of the payments made by :name or for them while they are under 18, including any a guardian made. It shows what each payment was for, never what was said in a therapy. You can\'t pay or ask for a refund from here.',
        'back' => 'Back to your profile',
    ],
    'filters' => [
        'title' => 'Filter payments',
        'from' => 'From',
        'to' => 'To',
        'status' => 'Status',
        'any_status' => 'Any status',
        'apply' => 'Apply filters',
        'clear' => 'Clear filters',
        'invalid_date' => 'Enter a date like 2026-01-31.',
        'to_before_from' => 'The "To" date must be on or after the "From" date.',
        'invalid_status' => 'Choose a status from the list.',
    ],
    'empty' => [
        'own' => 'You haven\'t made any payments yet. When you pay for a therapy, a session or a group, it will show here.',
        'ward' => 'No payments have been made by or for :name yet.',
        'filtered' => 'No payments match these filters.',
    ],
    'list' => [
        'label' => 'Payments',
        'date' => 'Date',
        'paid_for' => 'Paid for',
        'amount' => 'Amount',
        'status' => 'Status',
        'reference' => 'Reference',
        'refund' => 'Refund',
        'unknown_subject' => 'A payment',
        'paid_by_your_organisation' => 'Paid by your organisation',
        'paid_by_their_organisation' => 'Paid by their organisation',
        // SCRUM-620 (SCRUM-593): who paid, when it wasn't the person whose place it is -- a guardian.
        'paid_by_your_guardian' => 'Paid by your guardian :name',
        'paid_by_you' => 'Paid by you',
        'paid_by_another_guardian' => 'Paid by another guardian',
        'paid_for_ward' => 'For :name',
        // SCRUM-620 (review): the guardian's account is gone; no longer their ward (ended, or turned 18).
        'paid_by_your_guardian_unnamed' => 'Paid by your guardian',
        'paid_for_former_ward' => 'For a former ward',
        'loading' => 'Loading payments',
        // SCRUM-623 (SCRUM-593): the payer's own refund request for a payment they made for someone else's place (a
        // guardian for their ward) -- the only place they can ask.
        'refund_request' => [
            'ask' => 'Request a refund',
            // Read out on the button; :label is what was paid for, :date the payment's date.
            'ask_label' => 'Request a refund of :label, paid on :date',
            'reason_label' => 'Why do you want a refund?',
            'reason_hint' => 'An administrator reviews every request. The access of the person you paid for stays as it is.',
            // Not on a simulated payment (no money moved -- payments.simulated.refund_note says so instead).
            'money_back' => 'If it is approved, the money goes back to the card or account you paid with.',
            // The latest request was declined; they may ask again (as the therapy page says).
            'declined' => 'Your previous refund request was declined. You may request again.',
            'too_short' => 'Please write at least 10 characters about why you want a refund.',
            'too_long' => 'Please keep it under 1000 characters.',
            'submit' => 'Send refund request',
            'cancel' => 'Cancel',
            'sent' => 'Your refund request has been sent. An administrator will review it.',
            'pending' => 'Refund requested: waiting for an administrator\'s review.',
            'failed' => 'Your refund request couldn\'t be sent. Please try again later.',
        ],
    ],
    // A payment's status (transactions.status).
    'status' => [
        'PENDING' => 'Pending',
        'SUCCESS' => 'Paid',
        'FAILED' => 'Failed',
        'ABANDONED' => 'Not completed',
        // SCRUM-612: paid after the price changed -- not accepted, refunded automatically.
        'PRICE_CHANGED' => 'Price changed: refunded',
        // SCRUM-595: a group place already paid for -- not accepted, refunded automatically.
        'ALREADY_PAID' => 'Already paid: refunded',
        'unknown' => 'Unknown',
    ],
    // A refund's status (refunds.status); :amount is only there when the amount may be shown.
    'refund' => [
        'PENDING' => 'Refund approved',
        'PROCESSING' => 'Refund in progress',
        'SUCCESS' => 'Refunded',
        'FAILED' => 'Refund failed',
        'unknown' => 'Refund',
        'with_amount' => ':status: :amount',
    ],
    // SCRUM-531: a PDF receipt for a payment the person made themselves (PaymentHistoryList.vue's link; the PDF is
    // resources/views/pdf/receipt.blade.php). A receipt, never a tax invoice.
    'receipt' => [
        'download' => 'Download receipt',
        'download_label' => 'Download the receipt for :label, :date (PDF)',
        'pdf' => [
            'title' => 'Payment receipt',
            'not_invoice' => 'This is a receipt confirming a payment made on TalkTherapy. It is not a tax invoice.',
            'issued_to' => 'Issued to',
            'reference' => 'Reference',
            'paid_on' => 'Date paid',
            'paid_for' => 'Paid for',
            'amount' => 'Amount paid',
            'currency' => 'Currency',
            'status' => 'Status',
            'refunds' => 'Refunds',
            'refunded_total' => 'Total refunded',
            'net' => 'Amount paid after refunds',
            'unknown_subject' => 'A payment on TalkTherapy',
            // A therapy's (or a session's) "Paid for": a receipt never names the counsellor (PaymentSubjectLabel::forReceipt()).
            'therapy' => 'Therapy',
            'footer' => 'TalkTherapy payment receipt, issued on :date. Not a tax invoice.',
            // SCRUM-564 (SCRUM-561): a receipt for a simulated payment (a testing server) -- no money was taken.
            'simulated_title' => 'Simulated receipt',
            'simulated_notice' => 'Simulated receipt: this payment was made while payments were off for testing. No money was taken.',
            'simulated_footer' => 'TalkTherapy simulated receipt, issued on :date. No money was taken.',
            // SCRUM-568 (M6): under the refunds of a simulated payment.
            'simulated_refunds' => 'Simulated refunds: no money was sent back.',
        ],
    ],
    // SCRUM-564 (SCRUM-561): back from a real checkout made just before payments were switched to simulated (a testing
    // server) -- Paystack can't be asked now, so its webhook confirms it.
    'callback' => [
        'confirm_shortly' => "Thank you. We'll confirm your payment shortly. You don't need to pay again.",
    ],
    // SCRUM-564 (SCRUM-561): where a client would pay for a therapy, session or group place whose payments are simulated
    // (a testing server, or one started while it was). The price still shows; nothing is charged.
    'simulated' => [
        'price' => ':price, free during testing',
        'free' => 'Free during testing',
        'continue' => 'Continue',
        'banner_note' => 'Payments are off while we test, so this is free. Press Continue.',
        // TherapyPaymentDetails.vue, under the counsellor's "require payment" setting.
        'gate_note' => 'Payments are off while we test: "paying" here is free, and only asks them to press Continue.',
        // The therapy and group forms, under the price.
        'form_hint' => 'Payments are off while we test, so this will be free. The price still shows.',
        // SCRUM-568 (M6): a simulated payment's refund -- under the refund request, and on a refunded payment.
        'refund_note' => 'This payment was simulated, so no money goes back. A refund still goes through every step, so you can see how it works.',
        'refund_done' => 'Simulated refund: no money moved.',
    ],
    // TherapyPaymentDetails.vue -- a therapy's or group's payment section.
    'details' => [
        // SCRUM-547 (P8-7): one line per counsellor whose provider organisation shares their earnings. The
        // organisation's name only, never the terms.
        'practises_with' => ':counsellor practises with :organisation.',
    ],
    // SCRUM-599: a per-session paid group's counsellors -- who has paid for each paid session
    // (GroupSessionPaymentRoster.vue, GetGroupSessionPaymentRosterAction).
    'session_roster' => [
        'title' => 'Who has paid, by session',
        'intro' => 'Each paid session, newest first, with every current member.',
        'paid_count' => ':paid of :total paid or covered',
        'standing' => [
            'paid' => 'Paid',
            'organisation' => 'Covered by an organisation',
            'unpaid' => 'Not paid',
            'joined_later' => 'Joined later',
            'pending' => 'Payment started',
            'failed' => 'Payment failed',
        ],
        'empty' => 'No paid sessions yet.',
        'no_members' => 'No members yet.',
        'loading' => 'Loading payments',
        'load_failed' => 'Could not load who has paid. Try again in a moment.',
        'pages' => 'Session payment pages',
        'not_per_session' => 'This group is not paid for per session.',
    ],
    'links' => [
        // TherapyPaymentDetails.vue, under a therapy's payment section.
        'all_payments' => 'See all your payments',
        // The guardian hub (GuardianshipSection.vue), on a minor ward's row.
        'ward' => 'Payments',
        'ward_label' => 'See :name\'s payments',
    ],
    // SCRUM-608: an amount field's refusals (App\Http\Requests\Concerns\NormalizesMoneyInput::moneyMessages()).
    'amount_input' => [
        'not_a_number' => 'Enter the amount as a number, like 1,500 or 1500.50.',
        'whole_number' => 'Enter a whole amount, with no pesewas or cents.',
        'too_many_decimals' => 'Use at most two decimal places.',
        'above_zero' => 'Enter an amount above 0.',
        'not_negative' => 'The amount can\'t be below 0.',
        'too_large' => 'Enter an amount of :max or less.',
    ],
    // SCRUM-612: a payment that came back successful after the price changed (PaymentRefundedAfterPriceChangeNotification,
    // and the banner on return from the checkout). It was not accepted and is refunded in full automatically.
    'price_changed_refund' => [
        'subject' => 'The price changed, so your payment is being refunded',
        'intro' => 'The price changed while you were paying, so we did not accept your payment of :amount (reference ":reference").',
        'refunding' => 'It is being refunded to you in full. You don\'t need to do anything. A refund can take a few working days to show on your statement.',
        'no_access' => 'This payment unlocked nothing. To continue, pay the new price.',
        'organisation_intro' => 'The price changed while your organisation\'s payment for this was being confirmed (reference ":reference"), so it was not accepted.',
        'organisation_refunding' => 'It is being returned to your organisation in full.',
        'organisation_no_access' => 'This payment unlocked nothing. To continue, start the payment again: it will be worked out from the new price.',
        'action' => 'See your payments',
        'center_title' => 'The price changed, so your payment is being refunded',
        'center_body' => 'Pay the new price to continue.',
        'center_body_organisation' => 'Your organisation\'s payment is being returned. Start the payment again to continue.',
        'banner' => 'The price changed while you were paying, so your payment was not accepted. It is being refunded to you in full. To continue, pay the new price.',
    ],
    // SCRUM-612: an automatic refund of an organisation's card charge (refused because the price changed) failed -- to the
    // organisation's admins (OrganizationFinancedRefundFailedNotification).
    'organisation_refund_failed' => [
        'subject' => 'A refund to your organisation could not be completed',
        'intro' => 'A charge to your organisation\'s card (reference ":reference") was not accepted because the price changed while it was being confirmed. We tried to refund it to your card, but the refund could not be completed.',
        'follow_up' => 'Our team has been told and will follow up with you.',
        'center_title' => 'A refund to your organisation could not be completed',
        'center_body' => 'A charge refused because the price changed could not be refunded. Our team will follow up.',
        // SCRUM-595: refused because the member's group place was already paid for.
        'intro_already_paid' => 'A charge to your organisation\'s card (reference ":reference") was not accepted because the member\'s place had already been paid for. We tried to refund it to your card, but the refund could not be completed.',
        'center_body_already_paid' => 'A charge refused because the member\'s place was already paid for could not be refunded. Our team will follow up.',
    ],
    // SCRUM-595: a member of a group having their organisation pay for their place, pay-per-use (TherapyPaymentDetails.vue,
    // the session actions, OrganisationPaysChoice.vue).
    'organisation_pays' => [
        'question' => 'Who pays for your place?',
        'yourself' => 'I pay myself',
        'by_organisation' => 'Paid by :organisation',
        'by_organisation_help' => 'Your organisation pays the listed price. Nothing is charged to you.',
        'continue' => 'Continue',
        'done' => 'Your organisation has paid for your place.',
        'already_paid' => 'Your place was already paid for, so your organisation\'s payment is being returned to it. Your place stays paid for.',
        'pending' => "Your organisation's payment is being confirmed. This page will show it once it is.",
        'failed' => "Your organisation's card couldn't be charged. You can try again, or pay yourself.",
        'group_not_accepting' => "This group doesn't accept members whose organisation pays for them, so you pay for your place yourself.",
        // SCRUM-595 (the product owner's decisions): an organisation never pays for a group its own member created, and
        // only up to its group place cap.
        'own_group' => "Your organisation doesn't pay for places in groups you created, so you pay for your place yourself.",
        'no_cap' => "Your organisation hasn't set how much it pays for a group place yet, so you pay for your place yourself.",
        'over_cap' => "This group's price is above what your organisation pays for a group place, so you pay for your place yourself.",
    ],
    // SCRUM-595 (security review): a group place's payment that came back successful after that place was already paid for
    // (PaymentRefundedAfterPriceChangeNotification with reason already_paid; RefundPaymentAfterPriceChangeAction).
    'already_paid_refund' => [
        'subject' => 'Your place was already paid for, so this payment is being refunded',
        'intro' => 'Your place had already been paid for, so we did not accept your payment of :amount (reference ":reference").',
        'organisation_intro' => 'Your place had already been paid for, so your organisation\'s payment (reference ":reference") was not accepted.',
        'organisation_refunding' => 'It is being returned to your organisation in full.',
        'no_change' => 'Your place stays paid for. You don\'t need to do anything.',
        'center_title' => 'Your place was already paid for, so a payment is being refunded',
        'center_body' => 'Your place stays paid for. The extra payment is being refunded in full.',
        // On return from the checkout (usePayment.js) -- not a failure: the place is paid.
        'banner' => 'Your place was already paid for, so this payment is being refunded to you. Your place stays paid for.',
    ],
    // SCRUM-621 (SCRUM-593 M3): a guardian paid for their ward's place with their own card. The ward is told
    // (PaymentMadeForYouNotification), the guardian gets a confirmation (PaymentForWardConfirmedNotification), and the
    // ward is told when that payment is refunded (PaymentForYouRefundedNotification). What was paid for is
    // PaymentSubjectLabel's words; the guardian's confirmation names the ward and the counsellor only while they are still
    // the ward's guardian that counts (GuardianPayment).
    'guardian_paid' => [
        'ward' => [
            'subject' => 'Your guardian paid for your place',
            'intro' => 'Your guardian :name paid :amount for :label.',
            'intro_unnamed' => 'Your guardian paid :amount for :label.',
            'no_action' => 'You don\'t need to pay for this yourself.',
            'center_title' => 'Your guardian :name paid for :label',
            'center_title_unnamed' => 'Your guardian paid for :label',
            'center_body' => 'You don\'t need to pay for this yourself.',
        ],
        'payer' => [
            'subject' => 'Your payment for your ward is confirmed',
            'subject_former' => 'Your payment is confirmed',
            'intro' => 'You paid :amount for :ward\'s place: :label (reference ":reference").',
            'intro_former' => 'You paid :amount for a former ward\'s place: :label (reference ":reference").',
            'receipt' => 'Your receipt is on your payments page.',
            'center_title' => 'You paid for :ward\'s place',
            'center_title_former' => 'You paid for a former ward\'s place',
        ],
        'refunded' => [
            'subject' => 'A payment made for you was refunded',
            'intro' => 'The payment your guardian :name made for :label (:amount) has been refunded to them.',
            'intro_unnamed' => 'The payment your guardian made for :label (:amount) has been refunded to them.',
            'access' => 'Your access to the platform and your therapy is unaffected by this refund.',
            'center_title' => 'A payment made for you was refunded',
            'center_body' => 'Your guardian\'s payment for :label was refunded to them.',
        ],
        // The guardian's own "refund processed" email (RefundSucceededNotification) -- their ward's access, not theirs.
        'payer_refund_access' => 'The access of the person you paid for is unaffected by this refund.',
        // The same, for a declined request (RefundRequestRejectedNotification) and in the centre's short entries
        // (RefundFailedNotification, RefundRequestRejectedNotification).
        'payer_declined_access' => 'The access of the person you paid for is unaffected by this decision.',
        'payer_access_short' => 'The access of the person you paid for is unaffected.',
        'action' => 'See your payments',
        'a_place' => 'a place on TalkTherapy',
    ],
    // SCRUM-605: starting a payment (or an organisation's charge) while the price was being changed.
    'errors' => [
        // SCRUM-616: the place is already on the organisation's retainer invoice, or still the organisation's to pay.
        'already_billed_to_organisation' => 'Your organisation pays for this under its plan, so there is nothing for you to pay.',
        'price_changed' => 'The price changed while your payment was starting. Nothing was charged. Check the new price and try again.',
        // SCRUM-612: too many of the payer's payments were refunded today because they changed the price (EnsureCanInitiateChargeAction).
        'price_changed_too_often' => 'The price changed several times while you were paying for this. Please try again later.',
        // SCRUM-594/595: a group place is paid for only once a counsellor would share the payment.
        'group_no_counsellor' => 'Payment opens once a counsellor has joined this group.',
        // SCRUM-619/620 (SCRUM-593): someone else (the client or their guardian) has a checkout for this place open -- it
        // holds the price for up to an hour (TherapyPrice::PENDING_LOCK_MINUTES).
        'payment_in_progress' => 'Someone else has already started paying for this. Their checkout holds the price for up to an hour: try again once it has finished or the hour is up.',
        // SCRUM-620 (SCRUM-593): a guardian pays for their ward's place as themselves -- never through an organisation.
        'ward_with_organisation' => 'You can pay for your ward\'s place yourself, but not through an organisation.',
        // SCRUM-620: the ward's organisation covers this one-to-one therapy (and the ward hasn't chosen to pay themselves).
        'ward_covered_by_organisation' => 'Your ward\'s organisation covers this therapy, so there is nothing for you to pay.',
        // SCRUM-620 (SCRUM-593): the same two answers, to a guardian paying for their ward's place.
        'ward_already_billed_to_organisation' => 'Your ward\'s organisation pays for this under its plan, so there is nothing for you to pay.',
        'ward_organisation_charge_pending' => 'Your ward\'s organisation is already paying for this, and its payment is still being processed. Try again once it has finished -- if it fails, you can pay then.',
        'organisation_charge_pending' => 'Your organisation\'s payment for this is still being processed. Try again once it has finished -- if it fails, you can pay yourself then.',
    ],
];

<?php

// SCRUM-530 / SCRUM-534: the payment history pages -- a client's own payments (/payments) and a guardian's read-only
// view of a minor ward's (/guardian/wards/{ward}/payments), which share one list (PaymentHistoryList.vue). What a row
// was for comes from the server (PaymentSubjectLabel) and is never a therapy's or session's own name.
return [
    'page' => [
        'title' => 'Your payments',
        'intro' => 'Every payment made from your account, newest first. A refund is shown under the payment it belongs to.',
    ],
    'ward' => [
        'title' => ':name\'s payments',
        'intro' => 'A read-only view of the payments made from :name\'s account while they are under 18. It shows what each payment was for, never what was said in a therapy. You can\'t pay or ask for a refund from here.',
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
        'ward' => 'No payments have been made from :name\'s account yet.',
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
        'loading' => 'Loading payments',
    ],
    // A payment's status (transactions.status).
    'status' => [
        'PENDING' => 'Pending',
        'SUCCESS' => 'Paid',
        'FAILED' => 'Failed',
        'ABANDONED' => 'Not completed',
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
    // SCRUM-605: starting a payment (or an organisation's charge) while the price was being changed.
    'errors' => [
        'price_changed' => 'The price changed while your payment was starting. Nothing was charged. Check the new price and try again.',
        'organisation_charge_pending' => 'Your organisation\'s payment for this is still being processed. Try again once it has finished -- if it fails, you can pay yourself then.',
    ],
];

<?php

// SCRUM-532: a counsellor's earnings and payouts history (resources/js/Pages/Counsellor/Earnings.vue), its CSV
// (ExportCounsellorEarningHistoryAction -- the CSV's header row is `columns`, so page and file name each field alike)
// and the pending balances on the settings page's Payouts section. What an earning was for comes from the server
// (PaymentSubjectLabel) and never names the client or a therapy's own name.
return [
    'page' => [
        'title' => 'Earnings and payouts',
        'intro' => 'Everything you have earned and every payout, newest first. Private to you.',
        'back' => 'Back to payouts',
        'tabs' => 'Show',
        'earnings_tab' => 'Earnings',
        'payouts_tab' => 'Payouts',
        'download' => 'Download CSV',
        'download_hint' => 'The file has the same fields as the list below, for the dates you chose. Dates are in UTC.',
        'download_apply_first' => 'Apply the dates you entered to download them.',
    ],
    'filters' => [
        'title' => 'Filter by date',
        'from' => 'From',
        'to' => 'To',
        'apply' => 'Apply',
        'clear' => 'Clear',
    ],
    'pending' => [
        'title' => 'Pending balance',
        'intro' => 'Earned but not yet paid out, in each currency.',
        'earnings' => '{1} :count earning|[2,*] :count earnings',
        'withdrawable' => 'Withdrawable',
        'not_withdrawable' => 'Not in your payout currency',
        'none' => 'Nothing pending.',
    ],
    'empty' => [
        'earnings' => 'No earnings yet. When a client or an organisation pays for your sessions, each earning will show here.',
        'payouts' => 'No payouts yet.',
        'filtered' => 'Nothing between these dates.',
    ],
    // The fields of each row, on the page and as the CSV's header row.
    'columns' => [
        'date' => 'Date',
        'description' => 'For',
        'paid_by' => 'Paid by',
        'currency' => 'Currency',
        'gross' => 'Gross',
        'fee' => 'Platform fee',
        'fee_waived' => 'Fee waived',
        // SCRUM-542: a provider organisation's revenue share of the earning, and which organisation took it.
        'organisation_share' => 'Organisation share',
        'organisation' => 'Shared with',
        'net' => 'Net',
        'reference' => 'Reference',
        'amount' => 'Amount',
        'status' => 'Status',
        'earnings' => 'Earnings',
    ],
    // What an earning came from (PaymentSubjectLabel::forCounsellorEarning) -- system data only: never the client, never
    // a therapy's or session's own name. A group earning keeps the shared "Group therapy (started ...)".
    'labels' => [
        'therapy' => 'Therapy #:id, started :date',
        'session' => 'Session on :date',
        'session_undated' => 'Session',
        'group_session' => 'Group session on :date',
        'group_session_undated' => 'Group session',
    ],
    'list' => [
        'earnings_label' => 'Earnings',
        'payouts_label' => 'Payouts',
        'unknown_subject' => 'An earning',
        'show_earnings' => 'Show its earnings',
        'hide_earnings' => 'Hide its earnings',
        'payout_earnings' => 'Earnings in this payout',
        'payout_earnings_none' => 'No earnings are linked to this payout any more.',
        'payout_earnings_failed_note' => 'This payout failed, so its earnings went back to your pending balance.',
        'load_more' => 'Load more',
        'retry' => 'Try again',
        'load_failed' => 'Could not load these earnings. Try again.',
        'loading' => 'Loading',
    ],
    'paid_by' => [
        'client' => 'Client',
        'organisation' => 'Organisation',
    ],
    // An earning's status (CounsellorEarningStatusEnum).
    'status' => [
        'PENDING' => 'Pending',
        'PROCESSING' => 'Being paid out',
        'PAID_OUT' => 'Paid out',
        'FAILED' => 'Failed',
        'REVERSED' => 'Reversed',
        'unknown' => 'Unknown',
    ],
    // A payout's status (CounsellorPayoutStatusEnum).
    'payout_status' => [
        'PENDING' => 'Pending',
        'PROCESSING' => 'Processing',
        'SUCCEEDED' => 'Succeeded',
        'FAILED' => 'Failed',
        'unknown' => 'Unknown',
    ],
    // SCRUM-565 (SCRUM-561): rows made while payments were simulated on this server -- no real money moved.
    'simulated' => [
        'earning' => 'This is what you would have been paid',
        'payout' => 'Simulated: not sent',
        'paid_out' => 'Simulated: not paid',
        'pending_title' => 'Simulated balance',
        'pending_intro' => 'What simulated payments would have earned you and is not yet "paid out". This is not money you are owed, and it is never added to your pending balance.',
        'csv_section' => 'Simulated: payments were simulated on this server, so no real money moved. These rows are not in the totals above.',
    ],
    // The settings page's Payouts section.
    'section' => [
        'see_all' => 'See all earnings and payouts',
    ],
];

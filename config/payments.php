<?php

return [
    // TT-7.10a/SCRUM-467 (security review): a personal payment's platform fee is decided as it stood when checkout
    // started (transactions.created_at). A waiver in force then is kept only if the payment succeeds within this many
    // minutes, or while that same waiver is still in force -- so a checkout opened during a fee-free period and paid
    // long after it ended doesn't skip the fee.
    'fee_waiver_checkout_grace_minutes' => (int) env('PAYMENTS_FEE_WAIVER_CHECKOUT_GRACE_MINUTES', 30),

    // SCRUM-542 (P8-2): whether a provider organisation's agreed revenue share (SCRUM-541) is taken from its counsellors'
    // personal-payment earnings as they are generated (GenerateCounsellorEarningsAction). Off: no organisation earning
    // is written and every counsellor earning keeps gross - fee as its net, exactly as before. Turning it on affects
    // earnings generated from then on only; turning it off again leaves shares already taken as they are.
    'organization_revenue_share' => [
        'enabled' => filter_var(env('PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    // SCRUM-544 (P8-4): a provider organisation's payout account (OrganizationPayoutAccount). After a platform
    // administrator approves an account -- the first one and every change -- organisation payouts (P8-5) wait this many
    // hours before using it (usable_from), so the organisation's owners and admins, who are all told of every change,
    // have time to object to one they didn't expect. Never less than 24 hours (security review): a shorter wait would leave
    // too little time to notice a hijacked account. The routes and the dashboard section are behind the revenue-share
    // flag above.
    'organization_payout_account' => [
        'usable_after_hours' => max(24, (int) env('PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS', 72)),
        // Per organisation: how many times an hour its payout account may be submitted (each one calls Paystack and
        // notifies every owner and admin).
        'submissions_per_hour' => 5,
    ],

    // SCRUM-544 (security review): Paystack account resolves per person per day, counsellor payout destinations and
    // organisation payout accounts together -- stops anyone using the forms to look up whose account a number is.
    'account_resolves_per_day' => 30,

    // SCRUM-549: a refund still PENDING or PROCESSING this many days after it was approved (refunds.created_at) is
    // looked up with Paystack once a day (AlertStuckRefundsAction), and -- with no definite answer -- the platform
    // administrators are told once. Its payment's counsellor earnings stay out of payouts until it settles. At least 1.
    'stuck_refund_alert_after_days' => max(1, (int) env('PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS', 3)),

    // SCRUM-561 (TT-7.12): "payments off" for a testing server -- every paid flow works for free and every money record
    // is still made, marked is_simulated, and never sent to Paystack. Off by default. Read only through
    // App\Support\SimulatedPayments, never directly: it is allowed only when APP_ENV is local, testing or staging and the
    // Paystack keys aren't live ones (sk_live_... / pk_live_...). Anywhere else the app refuses to boot with it on
    // (AppServiceProvider). Turning it off leaves everything started while it was on free and simulated.
    'simulated' => filter_var(env('PAYMENTS_SIMULATED', false), FILTER_VALIDATE_BOOL),
];

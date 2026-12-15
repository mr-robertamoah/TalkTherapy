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
];

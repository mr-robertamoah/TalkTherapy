# Provider organisations receive money -- discovery proposal (SCRUM-536, P8)

Status: proposal, for the user's decisions. No code written.
Date: 2026-12-14. Epic: SCRUM-509 (payments). User decision 2026-12-12: "Yes, plan it."

## 1. Summary

Today no organisation ever receives money on TalkTherapy. Clients pay counsellors. Consumer organisations pay for their members. Provider organisations only set terms.

This proposal lets a provider organisation (a clinic or practice) take an agreed share of what its counsellors earn from personal payments. The organisation is paid by Paystack transfer to a bank or mobile money account that a platform admin has approved.

The share is split when the earning is created. It is stored as its own ledger row and paid out through a payout flow that mirrors the counsellor flow. Payments from one organisation to another (a sponsor or employer paying a clinic) are left for a later discovery.

One prerequisite comes first. Refunds of personal payments do not reverse counsellor earnings today. That has to be fixed before any organisation share is built on those payments.

## 2. Current state

### Who pays whom
- Personal payment: the client pays. `GenerateCounsellorEarningsAction::generateForIndividual()` and `generateForGroup()` give the counsellor gross minus the platform fee. No organisation is involved, even when the counsellor belongs to a provider organisation.
- Organisation card charge (pay-per-use): `ChargeOrganizationForModelAction` (~lines 70-76) needs every counsellor to have active compensation terms with the paying organisation. `EnsureOrganizationCanPayForModelAction` (~line 38) needs that organisation to be verified and `is_consumer`.
- Retainer: `RecordOrganizationInvoiceLineForSessionAction` writes `organization_invoice_lines`. The settlement transaction (`for` = `OrganizationInvoice`) creates one earning per line (`generateForSettledInvoice`).
- Counsellors can only join provider organisations (`EnsureOrganizationCanReceiveCounsellorApplicationsAction`, `RespondToOrganizationCounsellorRequestAction`). So any organisation that pays is paying its own counsellors. It is both provider and consumer. Its money goes out, never in.

### Compensation terms
- `organization_counsellor_compensations` (`OrganizationCounsellorCompensation`) is effective-dated and append-only. It has `type` FIXED/PERCENTAGE/FREE, `basis` COUNSELLOR_RATE/NEGOTIATED_RATE, `amount`, `percentage` and `negotiated_rate_amount`. Organisation and counsellor negotiate it (SCRUM-146 to 150: propose, counter, respond, expiry).
- `ComputeCounsellorCompensationShareAction` is the only place the share is calculated. It uses integer minor units and basis points.
- The terms say only what the counsellor gets when the organisation pays. They never give the organisation a cut.

### Ledger
- `counsellor_earnings`: `gross_amount`, `fee_amount`, `net_amount` (minor units), `currency`, `status` (PENDING, PROCESSING, PAID_OUT, FAILED, REVERSED), `platform_fee_waiver_id`, `waived_fee_amount`, `organization_invoice_line_id`, `counsellor_payout_id`. Status history is in `counsellor_earning_status_histories`.
- Invariant today: gross = fee + net.
- Idempotency: one earning set per transaction (`earnings()->exists()` under `lockForUpdate`). Retainer lines use a per-line check instead.
- Fees are decided once, through `ResolvePlatformFeePolicyAction` -> `PlatformFeePolicy`, and copied, never decided again (SCRUM-467).

### Payouts
- `counsellor_payout_accounts`: one per counsellor. Stores `recipient_code`, a masked number and `type` NUBAN/MOBILE_MONEY.
- `CreateCounsellorPayoutDestinationAction`: Paystack resolves the account number and returns the account name, then a transfer recipient is created. Changing the destination notifies the counsellor.
- Identity checks (`EnsureCanOnboardPayoutDestinationAction`): only the counsellor's existing platform verification plus Paystack's account-name check (the user's SCRUM-224 choice).
- `TriggerCounsellorPayoutAction`: locks the counsellor's PENDING earnings, checks the minimum threshold (`SettingsService::getMinimumPayoutAmount`), creates a `counsellor_payouts` row (reference `payout_<uuid>`) and marks the earnings PROCESSING. Then `ProcessCounsellorPayoutJob` sends the transfer.
- Payouts are held while the counsellor is suspended (`ResumeHeldPayoutsAction`).
- `ProcessPaystackWebhookJob` (~lines 44 and 99) sends every `transfer.*` event to counsellor payouts.
- `RecordCounsellorPayoutStatusAction` (lines 62 and 70) updates every earning on a payout without checking its status. This is known debt.

### Refunds
- Refunds are full only (`EnsureTransactionIsRefundEligibleAction`).
- `RecordRefundStatusAction` (~line 89) calls `ReconcileOrgFinancedRefundAction` **only** when `transactions.organization_id` is set. That action reverses PENDING earnings and flags PROCESSING and PAID_OUT ones for manual review.
- **Gap:** when a personal payment is refunded, the counsellor's earnings are not reversed. They stay PENDING and can be paid out.

### Fee waivers
- `PlatformFeeWaiverService` and `platform_fee_waivers` handle platform-wide waivers and per-counsellor ones (SCRUM-475, recognition).
- A waived fee is recorded on the earning (`waived_fee_amount`) and the counsellor keeps it.

### Organisation identity and roles
- `organizations` has `legal_name`, `registration_number`, `verified_at` (platform-admin verification through `CreateOrganizationVerificationRequestAction`), `billing_suspended_at`, `is_provider` and `is_consumer`.
- Admin roles: OWNER and ADMIN (`OrganizationAdminRoleEnum`, SCRUM-163).
- There is no tax, VAT, TIN or receipt handling anywhere in `app/` or `resources/js`.

### Read layer
- `documentation/features/payment-history-backend.md` (SCRUM-529): `ApplyPaymentHistoryFiltersAction`, `PaymentHistoryRowResource` (`kind` payment/earning/payout) and `GetOrganizationFinancedTransactionsAction`, where the admin check happens inside the action.
- Rows never carry a client's name, a therapy's name or a refund reason.

## 3. Questions, options and recommendation

### Q1. Business model

| Option | What it is | For | Against |
| --- | --- | --- | --- |
| A. Revenue share | The organisation takes an agreed % of what its counsellor earns from personal payments. | Fits today's flow. One number. 100% covers the "employed counsellor, clinic pays the salary" case. | The counsellor must agree, or they lose money without knowing. |
| B. Clinic as merchant | The client pays the clinic. The clinic pays the counsellor outside the platform. | Simple for clinics with salaried staff. | Same as A at 100%. Not worth a separate model. |
| C. Sponsor / B2B | A consumer organisation (employer, NGO) pays a provider organisation for its members' care. | The real "salary-style" revenue for clinics. | Needs new contract, eligibility and billing rules between two organisations. Today's charge rules assume one organisation. Big. |
| D. Flat fee per session | A fixed amount to the organisation per paid session. | Predictable. | Breaks on cheap sessions and on groups. |

**Recommendation: A**, with the share between 0% and 100% (so it covers B). C gets its own discovery later, once A is live.

### Q1b. Which organisation gets the share (a counsellor can belong to several)

| Option | For | Against |
| --- | --- | --- |
| A counsellor has at most one active revenue-share agreement. | No new therapy columns. Works for groups, where each counsellor's earning is split by their own agreement. | A counsellor can't share with two clinics at once. |
| A `provider_organization_id` on each therapy and group. | Precise. | A group's counsellors can belong to different organisations. Needs a choice in the booking flow and new columns on both therapy models, which works against the UnifiedTherapy consolidation (TT-1.1). |
| Split between all of the counsellor's organisations. | None worth having. | Arbitrary. |

**Recommendation:** one active revenue-share agreement per counsellor. It applies to personal payments created on or after its effective date, while the affiliation is active.

### Q2. Paying the organisation

| Option | For | Against |
| --- | --- | --- |
| A. Mirror the counsellor flow: an organisation payout account (Paystack resolve plus transfer recipient), with a platform admin approving the first account and every change. | Reuses the proven code path. Admin approval covers business identity, because an organisation has no personal verification to lean on. | A manual step for the platform team. |
| B. Paystack subaccounts and split payments at checkout. | Paystack moves the money, so it never sits on our balance. | A second payment model next to transfers. Breaks the "fee decided once, copied" design. Refunds and waivers get harder. Ghana availability and onboarding need checking. |
| C. Settle outside the platform (bank transfer by finance). | No code. | Doesn't scale. No audit trail. |

**Recommendation: A.** Rules:
- The organisation must be verified, a provider and not soft-deleted.
- Only the OWNER can add or change the payout account.
- A platform admin approves it, and checks that the account name matches `legal_name`.
- The Paystack account name is stored. The account number is stored masked only.
- Any change notifies every owner and admin. Payouts then wait 72 hours (proposed) before the new account can be used.
- An optional `tax_identification_number` is collected for statements (see Q5).

### Q3. Ledger: split when the earning is created, or settle separately

| Option | For | Against |
| --- | --- | --- |
| A. Split when the earning is created. The same locked step that writes the counsellor earning writes an `organization_earnings` row. | Same "decided once, copied" rule as fees and waivers. The counsellor sees the real amount at once. Refunds reverse both in one lock. | Touches `GenerateCounsellorEarningsAction`, which is high-risk code. |
| B. Periodic settlement. A monthly job takes the share from counsellor earnings. | Leaves the earnings code alone. | Takes back money the counsellor already saw as theirs. Races with counsellor payouts. Needs clawback. |
| C. A column on `counsellor_earnings` only (`organization_share_amount`), with no separate row. | Fewest tables. | Can't carry its own payout status and payout link without mixing two payees on one row. |

**Recommendation: A.** Add `organization_share_amount` to `counsellor_earnings` so the invariant stays visible on one row: gross = fee + organisation share + net. Store the organisation's own claim as an `organization_earnings` row with its own status.

**Storage pattern:**
- Separate organisation tables that mirror the counsellor ones, rather than a shared polymorphic "payee" ledger. This keeps the live counsellor money tables unchanged.
- Pull the shared Paystack transfer code out of `ProcessCounsellorPayoutJob` and use it in both flows. Make the threshold check accept either kind of payee.
- Record this as debt, to revisit if a third kind of payee ever appears.

### Q4. Who sees and controls payouts

| Option | For | Against |
| --- | --- | --- |
| A. OWNER controls the account and starts payouts. OWNER and ADMIN see revenue. | Money destination is the riskiest action, so the fewest people can do it. Matches the SCRUM-163 owner rules. | Owners must be active. |
| B. Any admin controls everything. | Simple. | One compromised admin can redirect revenue. |
| C. Payouts are automatic only (scheduled). | No clicks. | Harder to hold or check. Do it later on top of A. |

**Recommendation: A**, with a scheduled weekly payout as a later option. Also:
- A platform admin can start a payout for an organisation, as they can for counsellors.
- A provider revenue page reuses the P1 read layer. Add `GetOrganizationEarningHistoryAction`, with the admin check inside the action as `GetOrganizationFinancedTransactionsAction` does.
- `PaymentHistoryRowResource` gets new kinds `organizationEarning` and `organizationPayout`.
- Rows show only `PaymentSubjectLabel` text, the counsellor's display name, amounts, status and refunds. Never the client or any therapy text. Anonymous therapies stay anonymous.
- Counsellors see their split on their own earning rows (gross, fee, organisation share, net).

### Q5. Compliance (Ghana first)

These are **questions for a Ghana accountant or lawyer**. This document asserts no tax law.

1. Is the platform the principal (merchant of record) or an agent collecting for counsellors and clinics? This decides the VAT base: the whole payment, or only the platform fee.
2. Do VAT and the related levies (NHIL, GETFund, COVID levy, or whatever applies in 2027) apply to the platform fee? Does any health-services exemption apply to the counselling itself?
3. Must the platform withhold tax on payments to organisations, and to counsellors (who have no withholding today)? At what rate, and how is it reported to GRA?
4. Does the organisation need a TIN or Ghana Card number on file? Must statements carry it?
5. What documents must the platform issue to the organisation: a statement, a self-billed invoice or a VAT invoice? Is numbering or format mandated?
6. The Data Protection Act 2012: confirm that showing a clinic its counsellors' anonymised session revenue is fine under the current privacy notice.

**Options:**
- (a) Build payouts now, with monthly statements (not tax invoices) and an optional TIN, then add tax handling after the accountant's answer.
- (b) Wait for the accountant before building anything.
- (c) Copy another country's VAT rules.

**Recommendation: (a).** Keep statements and any tax figures behind the accountant's answer (ticket P8-8). Don't block the ledger on it. The ledger keeps every amount needed to add tax later.

## 4. Data model sketches

All money is integer minor units (pesewas). Percentages are integer basis points (0 to 10000). Status changes go through append-only `*_status_histories` tables, the same as today.

### 4.1 Revenue-share terms (on the existing negotiated agreement)
`organization_counsellor_compensations` gets:
- `revenue_share_bps` (unsigned smallint, nullable). Null means no revenue share.

Why here: it reuses the effective-dated, append-only row and the propose/counter/respond negotiation, so the counsellor has to agree. Rule, enforced under a lock: at most one active affiliation per counsellor with a non-null `revenue_share_bps`. A change opens a new compensation row through the negotiation flow.

The other option is a separate `organization_counsellor_revenue_shares` table with its own request type. That is cleaner in meaning but duplicates the negotiation. Not recommended.

### 4.2 Earning split
`counsellor_earnings` gets:
- `organization_share_amount` (unsigned int, default 0)
- `organization_id` (nullable FK): which organisation took the share.

New invariant: `gross_amount = fee_amount + organization_share_amount + net_amount`. An architecture test checks it.

`organization_earnings`:

| column | notes |
| --- | --- |
| id | |
| organization_id | FK |
| counsellor_earning_id | FK, **unique**. The idempotency key: one share per counsellor earning |
| transaction_id | FK, for refund lookup |
| counsellor_id | FK, for display and audit |
| organization_counsellor_compensation_id | FK, the exact terms row used |
| base_amount | what the % applied to |
| share_bps | copied, never re-read |
| amount | intdiv(base_amount * share_bps, 10000) |
| currency | char(3) |
| status | PENDING, PROCESSING, PAID_OUT, REVERSED, plus manual-review flags |
| organization_payout_id | nullable FK |
| timestamps | |

`organization_earning_status_histories`: status, source (generation, payout, refund_reconciliation, admin), message, actor_id, created_at.

### 4.3 Payout account
`organization_payout_accounts`:
- organization_id (unique)
- type (reuse `PayoutDestinationTypeEnum`)
- bank_code, bank_name, account_name, masked_account_number, recipient_code, currency
- status: PENDING_REVIEW, APPROVED, REJECTED
- created_by_id, reviewed_by_id, reviewed_at, usable_from (the 72-hour wait)
- tax_identification_number (nullable, encrypted cast)

`organization_payout_account_events` (audit): action (created, changed, approved, rejected), actor_id, reason, created_at. Mirrors `organization_billing_suspension_events`.

### 4.4 Payout
`organization_payouts`:
- organization_id, initiated_by_id
- reference (unique, prefix `org_payout_`), transfer_code
- amount, currency, status

Plus `organization_payout_status_histories`.

The webhook sends `transfer.*` events to counsellor or organisation payouts by reference prefix. Settling an organisation payout updates only the earnings that are still PROCESSING and tied to that payout. It does not copy the blanket update in `RecordCounsellorPayoutStatusAction`.

### 4.5 Statements (after the compliance answer)
`organization_statements`:
- organization_id, period_start, period_end
- number: sequential per organisation, unique
- gross_attributed, fee_total, share_total, reversed_total, paid_out_total, currency
- generated_at

Immutable once issued.

### 4.6 Code placement
- Calculation: `ComputeOrganizationRevenueShareAction`, the only place the share is computed, next to `ComputeCounsellorCompensationShareAction`.
- Generation: a private step in `GenerateCounsellorEarningsAction::createEarning()` for personal-payment branches only.
- Payouts: `app/Actions/Payout/` (`CreateOrganizationPayoutDestinationAction`, `TriggerOrganizationPayoutAction`, `RecordOrganizationPayoutStatusAction`) and a new `OrganizationPayoutService`, kept separate from `PayoutService` so the authorisation rules stay apart.
- Transfers: a shared `SendPaystackTransferAction`, pulled out of `ProcessCounsellorPayoutJob`.

## 5. How the split is computed

It applies only to personal payments (`transactions.organization_id` is null) for Therapy, Session or GroupTherapy. For each counsellor earning being created:

1. Find the counsellor's active affiliation whose latest compensation has `revenue_share_bps`. It must be in effect at `transaction.created_at`. The organisation must be verified, a provider and not deleted. If any of this fails, there is no share.
2. Decide the fee as today (`PlatformFeePolicy`).
3. Base amount = gross minus the fee that would apply without any waiver (see section 6).
4. Organisation share = intdiv(base x bps, 10000). Counsellor net = gross - fee - organisation share. Clamp at zero. Never pay out more than was collected.
5. Write both rows in the same locked database transaction.

It does not apply to:
- organisation card charges or retainer settlements. The payer is the organisation itself.
- payment-instrument checks (`for` is an Organization).

## 6. Fee waivers

When a waiver removes the platform fee, who gets the waived amount?

| Option | Result |
| --- | --- |
| A. The counsellor keeps it all. The organisation's share is computed on the un-waived net. | The waiver stays a gift to the counsellor, as intended for per-counsellor recognition waivers (SCRUM-475). |
| B. Split proportionally (share on the actual net). | The organisation benefits from the platform's gift to the counsellor. |

**Recommendation: A.** `waived_fee_amount` stays on the counsellor earning. `organization_earnings` copies `base_amount`, so the calculation can always be explained later.

## 7. Refunds and reversals

- **P8-0 (prerequisite):** refunding any successful transaction reverses its earnings. Turn `ReconcileOrgFinancedRefundAction` into a general `ReconcileRefundedTransactionEarningsAction` and call it for every refund in `RecordRefundStatusAction`. Organisation-financed transactions keep their organisation-admin notification.
- In the same lock, the matching `organization_earnings` rows are reversed:
  - PENDING: becomes REVERSED, with a history row.
  - PROCESSING or PAID_OUT: never changed automatically. Flagged for manual review, and the organisation's owners and admins and the platform admins are notified. Same as the counsellor rule.
- Running it again does nothing (REVERSED is final).
- Later option (not in P8): a negative adjustment row taken off the organisation's next payout. That needs a decision on what happens to a negative balance. Recorded as debt.

## 8. Holds

Organisation payouts are held, while earnings keep building up, when:
- the organisation is not verified, or is soft-deleted;
- the payout account is not APPROVED or not yet `usable_from`;
- the organisation is billing-suspended with a failed invoice (proposed; see decisions). Nothing is netted against what it owes. Invoices and revenue stay separate.

A counsellor's suspension holds only the counsellor's payouts, not the organisation's share.

## 9. Rollout (candidate tickets)

**P8-0: Refunds of personal payments reverse counsellor earnings (bug, prerequisite). Size S.**
- A successful refund of a personal transaction moves its PENDING earnings to REVERSED, with a history row whose source is refund reconciliation.
- PROCESSING or PAID_OUT earnings are flagged, never changed. Platform admins are notified.
- Organisation-financed refunds behave exactly as today. The existing tests pass.
- Fixing `RecordCounsellorPayoutStatusAction`'s blanket update is an optional extra in this ticket.

**P8-1: Revenue-share terms. Size M.**
- An organisation admin can propose `revenue_share_bps` (0 to 100%) through the existing compensation negotiation. The counsellor must accept or counter it.
- Refused if the counsellor already has another active revenue-share affiliation (checked under a lock).
- Allowed only when the organisation is verified and a provider.
- The counsellor sees the agreed % on their organisations page.

**P8-2: Split when the earning is created. Size L.**
- For personal individual and group payments, one `organization_earnings` row per counsellor earning that is covered. The unique `counsellor_earning_id` stops duplicates.
- gross = fee + organisation share + net on every earning, checked by an invariant test.
- The waiver rule from section 6 is applied and tested.
- No share is taken on organisation card charges, retainer settlements, ended affiliations or unverified organisations.
- The counsellor earning history shows the organisation share.

**P8-3: Reversing organisation earnings on refund. Size S.**
- The section 7 rules, in the same lock as P8-0.
- The organisation's owners and admins are notified, with a manual-review flag.

**P8-4: Organisation payout account. Size M.**
- An owner adds a bank or mobile money account, which Paystack resolves.
- The account goes to PENDING_REVIEW, and a platform admin approves or rejects it with a reason.
- Every change is logged in the events table, notifies all owners and admins, and starts the 72-hour wait.
- Admins can see the account but not edit it. The full account number is never stored or shown.

**P8-5: Organisation payouts. Size L.**
- An owner or a platform admin starts a payout of the organisation's PENDING earnings in the account's currency. The minimum threshold applies and there is no admin bypass.
- A lock stops the same earnings being claimed twice.
- The shared transfer code is pulled out. The webhook sends events by reference prefix.
- Holds as in section 8.
- A failed transfer returns the earnings to PENDING.

**P8-6: Provider revenue page. Size M.**
- An Inertia page for the organisation's owners and admins: earnings and payouts with P1 filters and paging.
- No client name, therapy name or refund reason, and anonymous therapies stay anonymous.
- The admin check happens inside the action.
- The admin payouts page lists organisation payouts and pending account approvals.

**P8-7: Telling clients. Size S.**
- A counsellor's profile and checkout say "Practises with {organisation}" when a revenue-share agreement is active. No amounts or %.

**P8-8: Monthly statements (after the accountant answers). Size M.**
- A sequentially numbered, immutable statement per organisation per month, shown on the revenue page and downloadable.
- Tax lines appear only if the accountant says so.

**Seed data and docs (inside P8-2 and P8-6):** a seeded provider organisation with an approved payout account, one counsellor at a 20% share, and paid and refunded personal payments; `documentation/seeded-data.md` and the feature docs updated.

**Later discovery:** organisation-to-organisation (sponsor / B2B) funding.

## 10. Risks

- **Money integrity.** Changing `GenerateCounsellorEarningsAction` touches every successful payment. Mitigations: the invariant test, the unique key, no change to how fees are decided, and a feature flag on writing the share.
- **Redirected revenue.** A compromised owner could change the payout account. Mitigations: admin approval, the 72-hour wait, and notifying every owner and admin.
- **Counsellor trust.** A share taken without clear consent. Mitigations: negotiation consent and visible splits.
- **Refund clawback.** Already-paid shares can't be taken back automatically. Manual review is the only answer in P8.
- **Tax exposure.** The platform may be treated as the merchant of record. Needs the accountant's answer before statements go out.
- **Parallel pipelines.** The organisation and counsellor payout code could drift apart. Mitigations: shared transfer code and threshold check, with debt recorded.
- **Paystack.** Ghana transfer recipient types and transfer fees must be confirmed in the sandbox for organisation accounts.
- **Reporting.** `GetPlatformStatsAction` must count organisation shares separately, or platform revenue figures will mislead.

## 11. Decisions for the user

1. Should a provider organisation take a % share of its counsellors' personal-payment earnings, from 0 to 100%? **Recommended: yes.** Sponsor or employer payments to clinics come later.
2. Can a counsellor share revenue with only one organisation at a time? **Recommended: yes, one.**
3. Must the counsellor agree to the share through the existing terms negotiation? **Recommended: yes.**
4. When the platform fee is waived, does the counsellor keep all of the waived amount? **Recommended: yes.**
5. Who can set the organisation's payout account and start payouts? **Recommended: owners only. Admins can view.**
6. Must a platform admin approve an organisation's payout account and every change? **Recommended: yes, with a 72-hour wait after a change.**
7. Should payouts be held while the organisation has a failed invoice, without netting? **Recommended: yes, hold. No netting.**
8. Should clients see "Practises with {organisation}"? **Recommended: yes, the name only.**
9. Can we fix the existing gap (personal refunds don't reverse counsellor earnings) first, as a bugfix? **Recommended: yes, now.**
10. Can we build payouts now and wait for a Ghana accountant before statements or tax lines? **Recommended: yes. Engage the accountant in parallel with P8-1 to P8-3.**

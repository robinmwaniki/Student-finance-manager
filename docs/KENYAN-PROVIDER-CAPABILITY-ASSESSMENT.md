# Kenyan payment and bank provider capability assessment

**Reviewed:** 20 December 2026  
**Scope:** Public provider documentation only. No provider accounts, credentials, sandbox calls, production access, or customer data were used.

## Decision summary

Keep CSV/XLSX statement import and manual transaction entry as the supported baseline. Treat payment initiation, merchant payment notifications, business-account reconciliation, and personal account-history aggregation as separate capabilities.

Do not advertise Daraja or BUNI as a general-purpose way to read a user's personal M-Pesa or bank transaction history. Public documentation reviewed for this assessment does not establish that capability for this application.

## Provider matrix

| Provider / surface | Publicly documented capability | What it does not establish | Environment and commercial notes | Recommendation |
|---|---|---|---|---|
| Safaricom Daraja | M-Pesa APIs include C2B merchant payment notifications, B2C disbursements, STK Push, transaction-status queries and business account-balance queries. C2B callbacks notify a merchant's registered PayBill/Till when payments are made to that short code. | A consumer-authorized API for downloading an arbitrary user's personal M-Pesa statement or full wallet history. A transaction-status query is not a general history feed; it requires transaction identifiers and is intended for status/reconciliation workflows. | Safaricom documents sandbox apps/simulation and a separate go-live process. Some production products require a live business PayBill/Till, business operators or a bulk-disbursement arrangement. Fees/eligibility must be confirmed for the selected production product. | Consider only for a later merchant/payment workflow, not personal expense-history sync. |
| KCB BUNI | Developer platform documents payment rails (P2P, C2B, B2B, B2C), account services, forex, instant payment notifications, bill query and account/customer validation. | Public pages reviewed do not confirm a generally available consumer account-aggregation endpoint that returns a user's complete historical transactions to a third-party personal-finance app. The exact subscribed API catalogue and access scope need confirmation with KCB. | BUNI provides a sandbox. Its FAQ says sandbox development is free; production transaction charges follow the published KCB tariff. The FAQ says a KCB or VOOMA account is required for production use. Production credentials are requested separately after sandbox testing. | Ask KCB whether a consented account-information/transaction-history API is available to an individual personal-finance use case, and obtain written scope, pricing and onboarding terms before implementation. |
| CSV/XLSX statement import | User-provided bank/M-Pesa statements can be parsed into previewable transaction drafts, subject to supported formats and validation. | Does not provide automatic updates; formats can change and may contain sensitive data. | No provider API subscription required. Existing import flow remains the fallback. | Maintain as the primary interoperable import path. Require preview, duplicate detection, reconciliation and explicit confirmation before ledger posting. |

## Security and product requirements before any live connector

1. Obtain written confirmation of the provider's supported data scope, eligible customer types, consent model, retention rules, rate limits, pricing and production onboarding.
2. Separate payment initiation from account-information access in both naming and architecture. Never infer that a payment API grants transaction-history access.
3. Use a provider adapter boundary. Keep provider-specific OAuth, signing, callback verification and response mapping outside core ledger services.
4. Store credentials only in approved secret storage; never commit keys, tokens, certificates or sample production credentials.
5. Validate callback authenticity using the provider's documented mechanism. Add replay protection, idempotency keys, duplicate detection and reconciliation.
6. Import provider data as pending drafts. Require user review and explicit confirmation before creating or changing posted ledger entries.
7. Make connection consent revocable. On disconnect, revoke provider tokens where supported and stop scheduled sync.
8. Preserve manual entry and statement import during provider outages. No provider outage may block ordinary finance workflows.

## Suggested next step

Before writing a provider adapter, request written answers from Safaricom and KCB on whether a personal-finance application can access an individual's transaction history, the consent/authorization flow, eligibility, production fees and onboarding requirements. Do not request or configure credentials as part of this documentation-only change.

## Official references

- Safaricom Daraja getting started: https://developer.safaricom.co.ke/apis/GettingStarted
- Safaricom C2B API: https://developer.safaricom.co.ke/apis/CustomerToBusiness
- Safaricom transaction status / account balance API catalogue: https://developer.safaricom.co.ke/apis/AccountBalance
- KCB BUNI overview: https://buni.kcbgroup.com/
- KCB BUNI getting started: https://buni.kcbgroup.com/getting-started
- KCB BUNI FAQ (sandbox and production charges / go-live): https://buni.kcbgroup.com/faqs/

---
This is a public-documentation assessment, not legal, regulatory, or provider approval. Revalidate the provider terms before any implementation or launch.

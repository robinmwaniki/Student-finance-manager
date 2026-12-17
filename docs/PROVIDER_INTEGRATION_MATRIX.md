# Kenyan payment and bank-data provider capability matrix

**Reviewed:** 17 December 2026  
**Scope:** provider discovery and sandbox/production eligibility only. No provider is connected by this document.

## Important distinction

Payment initiation, merchant collection callbacks, account validation, balance queries and a customer's historical account-transaction feed are different capabilities. A payment callback proves the status of a payment initiated through that integration; it does not grant access to a user's full M-Pesa or bank transaction history.

Student Finance Manager must not infer personal account history from payment APIs. A provider adapter may only be implemented after its official contract explicitly documents the required data-access operation, customer consent model, authentication, callback verification, production eligibility and charges.

## Provider comparison

| Provider | Publicly documented capabilities | Sandbox and production terms | Personal transaction-history access | Current decision |
|---|---|---|---|---|
| Safaricom Daraja 3.0 | Official portal describes Safaricom/M-PESA APIs for payment integration with web and mobile applications. | Portal supports developer registration and sandbox app testing. The public pages reviewed do not publish a complete production price/eligibility schedule for this project. Obtain the exact product's current go-live requirements and commercial terms from Safaricom before planning production. | Not established by the public API overview reviewed. Payment initiation, transaction-status queries and callbacks must not be treated as a general personal M-PESA statement/history API. | Sandbox discovery only. Do not implement a personal-history connector until Safaricom confirms an approved API and customer-consent process in writing. |
| KCB BUNI | Official portal lists Send Money, Receive Payments, Account Services and Open Ecosystem APIs. Account Services examples include forex, instant payment notifications, bill query and account/customer validation. | BUNI states sandbox development is free and uses test data, not real customer data. Production requires a KCB or VOOMA account, a go-live credential request after sandbox testing, and applicable charges under KCB's published tariff. The FAQ says sandbox usage is not limited by time or call count. | The public overview reviewed does not establish a general personal statement/transaction-history endpoint. Account validation and payment notifications are not equivalent to transaction-history access. Confirm the exact API, account scope and consent model with KCB. | Best candidate for a controlled sandbox evaluation if an appropriate account-data API is confirmed. Production is not free by default. |
| Other Kenyan banks | No single bank-neutral API contract is assumed by this project. Availability and scope must be confirmed with each bank. | Obtain each bank's official developer documentation, commercial terms, onboarding/KYC requirements, production approval and service limits. | Unverified until the individual bank confirms an authorized transaction-data endpoint. | Do not build a generic connector based on undocumented or reverse-engineered endpoints. |

## Verified provider facts and source links

### Safaricom Daraja 3.0

- [Safaricom Developers — API catalogue](https://developer.safaricom.co.ke/apis) describes Daraja 3.0 as a platform providing Safaricom and M-PESA APIs for payment integration to web and mobile apps.
- [Safaricom Developers — portal](https://developer.safaricom.co.ke/) supports developer registration, sandbox application creation and testing.
- The public pages reviewed do not provide enough evidence to state that a personal M-PESA transaction-history feed is available, that production access is free, or that this project is eligible for a particular production API.
- Before implementation, request written confirmation of the exact API product, customer-data scope, user-consent requirements, production onboarding, fees, callback authentication and support obligations from Safaricom through its official developer portal/support.

### KCB BUNI

- [BUNI FAQ](https://buni.kcbgroup.com/faqs/) states that sandbox development is free; production transaction fees may apply under the published KCB Bank Tariff; production credentials are requested after sandbox testing; and production API consumers must have a KCB or VOOMA account.
- The same FAQ states sandbox data is test data, not real customer or legal-entity data, and says sandbox usage is not limited by time or number of calls.
- [BUNI Getting Started](https://buni.kcbgroup.com/getting-started) documents account creation, application registration, generated client credentials, API subscription, sandbox keys and OAuth client-credentials testing.
- [BUNI API overview](https://buni.kcbgroup.com/) lists payment-network operations and account-service examples. The overview does not by itself prove availability of a personal transaction-history feed.
- Confirm the exact API contract and tariff for the selected use case before adding production configuration.

## Recommended integration sequence

1. **Keep manual imports as the dependable baseline.** The web application already supports preview-first CSV/XLSX statement imports; users review and confirm before ledger writes. See [CSV transaction import](CSV_IMPORT.md). The Android client also provides a permission-free manual SMS paste fallback; it does not scan the inbox or send raw message text to the server.
2. **Evaluate one sandbox use case at a time.** Start with the provider whose official catalogue contains the exact operation needed. Use synthetic sandbox data only. Sandbox success is not production approval.
3. **Separate payment flows from account-data imports.** If Daraja/BUNI is used for payment collection or initiation, model the payment intent and verified callback as a distinct feature. Do not import callbacks as the user's complete account history.
4. **Require production approval before enabling a provider.** Record the provider's signed/current API contract, eligibility, fees, rate limits, data scope, consent language, token lifecycle, webhook verification and operational contact.
5. **Preserve user control.** Provider transactions enter a pending, user-scoped review queue. No unverified provider response may silently create or modify a posted transaction.

## Security and implementation gates

Any future provider adapter must:

- Keep client secrets, access tokens and webhook secrets in server-side secret storage.
- Request explicit, purpose-specific user consent and support revocation/disconnection.
- Use least-privilege scopes and TLS; never collect PINs, passwords or card security codes.
- Verify callback authenticity using the provider's documented signature/authentication mechanism; reject unverifiable callbacks.
- Enforce idempotency and replay protection, reconcile partial failures, and retain a safe audit trail.
- Store only normalized transaction fields needed for review; do not retain raw statements or provider payloads beyond the documented operational need.
- Create pending drafts first; require user confirmation before posting to the ledger.
- Fail open for normal manual entry: provider outages must not block the core finance application.

## Open questions before production work

- Does Safaricom offer this project an approved personal M-PESA transaction-history API, or only merchant/payment products?
- Which specific BUNI API exposes account transactions for an authorized KCB/VOOMA customer, if any?
- What production contracts, KYC documents, pricing, rate limits and service-level commitments apply?
- What consent, data-protection, retention and dispute-handling terms apply to each provider?
- Which provider will supply a signed test contract and sandbox credentials for an implementation PR?

**Status:** research baseline only. Issue #194 remains open until a specific provider capability and production eligibility are verified, and the integration's consent, security, reconciliation and test criteria are implemented.

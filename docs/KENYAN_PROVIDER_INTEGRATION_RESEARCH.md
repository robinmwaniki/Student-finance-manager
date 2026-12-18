# Kenyan payment and bank data provider research

**Research date:** 18 December 2026  
**Scope:** Feasibility of consent-based transaction-data import for Student Finance Manager. This is a capability review, not an approval to connect to production financial rails.

## Executive summary

The first reliable release should continue to support manual entry, CSV/XLSX statement import and user-reviewed drafts. Publicly documented payment APIs must not be mistaken for personal account-history APIs: an API that initiates a payment, receives a merchant payment callback or sends a payout does not automatically grant access to an individual's M-Pesa or bank transaction history.

| Provider / route | Publicly documented capability | What it does not establish | Cost and production status | Recommended treatment |
| --- | --- | --- | --- | --- |
| Safaricom Daraja 3.0 | Developer portal offers M-PESA APIs and sandbox application testing. Its published FAQ describes API products, production app approval, HTTPS callback URLs and sandbox credentials. | The reviewed public material does not establish a general consumer endpoint for reading a user's complete M-PESA statement/history. The FAQ says a C2C API is not currently available. | Sandbox credentials are for testing. Production requires the relevant product, approval and business setup; obtain current commercial terms directly from Safaricom. | Treat as a possible merchant/payment callback integration, not as personal-history access. Do not build a “sync M-PESA history” feature on this assumption. |
| KCB BUNI | Developer portal lists payment collection/disbursement, interoperability and account-service capabilities. Public descriptions include forex, instant payment notifications, bill query and account/customer validation. | The reviewed catalogue does not establish a general personal current/savings-account transaction-history feed for this app. Payment notifications are not equivalent to historical statement access. | BUNI states sandbox development is free. Its FAQ says production may incur standard KCB tariff charges and requires a KCB or VOOMA account; production credentials are requested after sandbox testing. | Evaluate only a specific account-information API after KCB confirms scope, eligibility, customer consent model, production approval and fees in writing. |
| Equity Bank developer portal | An official developer portal describes an API ecosystem and publishes example transaction API shapes. | Public landing-page claims do not by themselves establish a supported personal-account aggregation/statement product, its data scopes, onboarding or service-level terms. | Pricing, eligibility, production approval and access to customer account data were not verified from the public material reviewed. | Contact Equity's API/partnership team for a documented account-information product and production onboarding pack before implementation. |
| Co-operative Bank | No public developer/API catalogue for consumer transaction-history access was verified in this research pass. | This is not proof that private partner APIs do not exist. | Pricing, eligibility and partner onboarding remain unverified. | Request written confirmation from the bank; do not scrape internet banking or collect bank passwords as a workaround. |
| User-provided CSV/XLSX/PDF statement | Works without a live provider partnership and can support multiple banks when formats are documented. | Format variation, duplicate rows and incomplete descriptions require user review; PDFs may need a separate parser. | No provider API fee; user obtains their own statement. | Keep this as the baseline import path. Parse locally where practical, show a preview, and only post after explicit confirmation. |

## Provider notes and evidence

### Safaricom Daraja

- The Daraja developer portal describes a platform for Safaricom/M-PESA APIs and supports creating sandbox applications for simulation.
- The official FAQ documents sandbox test credentials, API-product activation, production approval and HTTPS production callback requirements.
- The same FAQ says there is no C2C API available at the time of review. That is a material limitation for a personal-finance application seeking to read arbitrary consumer-to-consumer transfers.
- Daraja payment APIs should be evaluated only for their documented use cases (for example, merchant payment initiation or callbacks). A callback for a payment made to a business shortcode is not a user's complete M-PESA statement.

Official references:
- https://developer.safaricom.co.ke/
- https://developer.safaricom.co.ke/faqs

### KCB BUNI

- BUNI's public catalogue describes sending and receiving payments, interoperability and account services.
- Its account-service examples include forex, instant payment notifications, bill query and account/customer validation. Confirm whether any currently published product exposes historical transaction data before designing an adapter.
- BUNI's FAQ says sandbox development is free, production transaction fees may apply under KCB's tariff, and production use requires a KCB or VOOMA account. It directs developers to request production credentials after sandbox testing.
- Sandbox data is test data, not real customer data.

Official references:
- https://buni.kcbgroup.com/
- https://buni.kcbgroup.com/discover-apis
- https://buni.kcbgroup.com/faqs/
- https://buni.kcbgroup.com/getting-started

### Equity Bank

- Equity publishes an official developer portal describing its API ecosystem and examples.
- Before treating it as an account-data source, obtain the current API catalogue and written answers on supported account types, read-only transaction scopes, customer consent/authorization, production eligibility, pricing, rate limits, audit requirements and incident support.

Official reference:
- https://api-devops.developer.azure-api.net/

### Co-operative Bank

- This research pass did not verify a public consumer account-information API catalogue.
- Ask the bank whether it offers a partner API, statement feed or secure consent-based account-information service, and request its onboarding, security, pricing and production documentation.
- Do not infer non-availability from the absence of a public developer portal.

## Required provider due diligence

Before enabling any live provider, record and approve all of the following:

1. **Data scope:** exact accounts, transaction fields, historical lookback, refresh model and whether the API is account-information, payment initiation, merchant callback or payout only.
2. **Authorization:** end-user consent flow, legal basis, consent expiry/revocation and provider-issued authorization. Never ask users for their bank or M-PESA passwords, PINs, OTPs or session cookies.
3. **Commercial terms:** sandbox versus production charges, per-call/per-transaction fees, minimums, account eligibility, onboarding/KYC, production approval and any commercial-use restrictions.
4. **Security:** TLS, OAuth/client authentication, secret storage outside source control, least privilege, callback authentication, replay protection, rate limiting and redacted logs.
5. **Reliability:** documented rate limits, timeouts, retries, idempotency identifiers, webhook delivery guarantees, reconciliation and provider outage behavior.
6. **Data governance:** retention/deletion, user export, consent revocation, access audit, data residency and applicable Kenyan data-protection obligations. Obtain legal review before processing live financial-account data.
7. **Testing:** sandbox contract tests, forged callback rejection, replay/duplicate tests, partial failure recovery and cross-user isolation.

## Integration design recommendation

Keep the modular-monolith provider boundary. Each adapter should normalize only verified provider data into a common **pending import** contract; it must not write directly to posted income/expense records.

- Store provider identity, provider transaction ID/reference, account alias (not credentials), original amount/currency, provider event time, received time and a hash/fingerprint for duplicate detection.
- Use provider transaction IDs as the primary idempotency key when available. Secondary matching must be conservative and must not merge merely because amount, date and direction happen to match.
- Verify callbacks before accepting them; enforce replay windows and persist callback/event IDs.
- Keep raw provider payloads out of ordinary logs. If temporary retention is necessary for reconciliation, encrypt it, restrict access and define a short retention period.
- Present normalized fields and source to the user. Only a user-confirmed import may create a ledger transaction.
- Disconnecting a provider must revoke/disable credentials and stop future polling or callback processing without deleting already confirmed ledger records.
- Provider failure must never block manual entry, offline Android drafts or statement import.

## Current implementation boundary

No provider credentials, live integrations, production callbacks or paid subscriptions are configured by this research. The next implementation step is to choose one provider only after its specific account-data capability and commercial/authorization terms are confirmed. Until then, improve statement import and draft reconciliation as the provider-independent path.

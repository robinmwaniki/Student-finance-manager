# Kenyan payment and bank data provider research

**Research date:** 18 December 2026  
**Scope:** Feasibility of consent-based transaction-data import for Student Finance Manager. This is a capability review, not an approval to connect to production financial rails.

## Executive summary

The first reliable release should continue to support manual entry, CSV/XLSX statement import and user-reviewed drafts. Publicly documented payment APIs must not be mistaken for personal account-history APIs: an API that initiates a payment, receives a merchant payment callback or sends a payout does not automatically grant access to an individual's M-Pesa or bank transaction history.

| Provider / route | Publicly documented capability | What it does not establish | Cost and production status | Recommended treatment |
| --- | --- | --- | --- | --- |
| Safaricom Daraja 3.0 | Developer portal offers M-PESA APIs and sandbox application testing. Its published FAQ describes API products, production app approval, HTTPS callback URLs and sandbox credentials. | The FAQ says there is no C2C API currently available. Daraja payment initiation and merchant callbacks are not a general consumer M-PESA statement feed. | Sandbox credentials are for testing. Production requires the relevant product, approval and business setup; obtain current commercial terms directly from Safaricom. | Use only for documented merchant/payment use cases. Do not build personal M-PESA history sync on this assumption. |
| KCB BUNI | The current BUNI portal lists Account Services and Transaction Services, including Account Details, Transaction Query, Transaction Statement, Transaction Status and instant notifications. This is a credible statement/transaction-data candidate. | Public catalogue labels do not establish whether statement endpoints are available to an individual consumer account, their historical lookback, consent/authorization model or exact data fields. Detailed API docs require portal access. | BUNI says sandbox development is free; production transaction fees may apply under KCB's tariff. Production requires a KCB or VOOMA account and a separate request for production credentials after sandbox testing. | Prioritize written confirmation of Transaction Statement/Query eligibility, consumer-account access, consent flow, statement period, fees and production onboarding. |
| Equity Bank | Equity's official Host-to-Host & API Integration page describes institution/ERP and government-platform integrations for payments, collections and reporting, including real-time APIs. | The public page does not establish a general consumer account-history API or a personal-account aggregation product for this app. | Published requirements include an active Equity account, KYC, a signed integration request/agreement and technical documentation/test environment. Host-to-host installation is listed as free; transaction charges follow the prevailing tariff. | Treat as a corporate/institutional partnership route. Ask Equity whether an approved read-only account-statement/transaction API is available to this use case. |
| Co-operative Bank / Co-op Connect | The bank's official Corporate & Institutional Banking page describes Co-op Connect as an API-based integration exposing core banking services. Its Account Services list includes balance enquiry, full bank statement, mini bank statement and instant transaction notification. | The page is positioned for corporate/institutional customers; it does not establish that an individual retail customer or this personal-finance app qualifies. Exact statement fields, lookback, consent model and notification contract require confirmation. | Account tariffs vary by account type. The public page does not publish Co-op Connect API pricing or consumer eligibility; the bank links a dedicated developer portal. | This is a strong statement-data candidate. Confirm retail-account eligibility, user authorization, statement history limits, fees, sandbox and production approval before implementation. |
| User-provided CSV/XLSX/PDF statement | Works without a live provider partnership and can support multiple banks when formats are documented. | Format variation, duplicate rows and incomplete descriptions require user review; PDFs may need a separate parser. | No provider API fee; user obtains their own statement. | Keep this as the baseline import path. Parse locally where practical, show a preview, and only post after explicit confirmation. |

## Provider notes and evidence

### Safaricom Daraja

- The Daraja developer portal describes a platform for Safaricom/M-PESA APIs and supports creating sandbox applications for simulation.
- The official FAQ documents sandbox test credentials, API-product activation, production approval and HTTPS production callback requirements.
- The same FAQ says there is no C2C API available at the time of review. This limits direct person-to-person payment API coverage; it does not rule out separate approved bank account-information services.
- Daraja payment APIs should be evaluated only for their documented use cases (for example, merchant payment initiation or callbacks). A callback for a payment made to a business shortcode is not a user's complete M-PESA statement.

Official references:
- https://developer.safaricom.co.ke/
- https://developer.safaricom.co.ke/faqs

### KCB BUNI

- The current BUNI portal groups APIs into Account Services and Transaction Services. The public portal lists Account Details, Transaction Statement, Transaction Query, Transaction Status and instant notifications.
- These product names make BUNI a credible candidate for transaction retrieval. The detailed API contract requires portal access; confirm individual-account eligibility, read-only scope, consent/authorization, history window, pagination, fields and rate limits before implementation.
- BUNI's FAQ says sandbox development is free, production transaction fees may apply under KCB's tariff, and production use requires a KCB or VOOMA account. It directs developers to request production credentials after sandbox testing.
- Sandbox data is test data, not real customer data.

Official references:
- https://buni.kcbgroup.com/
- https://buni.kcbgroup.com/discover-apis
- https://buni.kcbgroup.com/faqs/
- https://buni.kcbgroup.com/getting-started
- https://sandbox.buni.kcbgroup.com/devportal/

### Equity Bank

- Equity's official Host-to-Host & API Integration page describes direct system integration between an institution's ERP or government platform and Equity for automated payments, collections and reporting. It lists real-time APIs for collections, validation and payments.
- Published onboarding requirements include an active Equity account, KYC documents, a signed integration request/agreement, and technical documentation plus a test environment from the institution. Host-to-host installation is listed as free; transaction charges follow the prevailing tariff.
- This is an institutional integration route, not proof of a general personal-account statement API. Ask Equity for written confirmation of any read-only account-information product and its eligibility for this use case.

Official reference:
- https://equitygroupholdings.com/ke/pay-send-money/corporate-institutional-banking/payment-services/host-to-host-api-integration/

### Co-operative Bank

- Co-op's official Corporate & Institutional Banking page describes Co-op Connect as an API-based integration that exposes core banking services. Its published Account Services list includes balance enquiry, full bank statement, mini bank statement and instant transaction notification.
- The page is positioned for corporate/institutional customers. It does not establish retail-customer eligibility for this personal-finance app, the consent model, historical lookback or API charges. The bank links a dedicated developer portal from the same page.
- Ask Co-op's API/relationship team for eligibility, authorization, data scope, statement limits, fees, sandbox and production onboarding.

Official references:
- https://www.co-opbank.co.ke/corporate/ict-infrastructure-construction/
- https://developer.co-opbank.co.ke/devportal/

## Recommended provider follow-up order

1. **Co-operative Bank Co-op Connect:** request details for Full Bank Statement, Mini Bank Statement and Instant Transaction Notification. Confirm whether individual retail customers can authorize a third-party personal-finance application, or whether the offering is limited to corporate/institutional integrations.
2. **KCB BUNI:** request the Transaction Statement and Transaction Query API contracts and confirm individual-account authorization, supported history window and production eligibility.
3. **Equity Bank:** request a read-only account-information/statement capability under its Host-to-Host/API partnership route; do not treat payment/collection APIs as statement access.
4. **Safaricom Daraja:** retain for documented merchant payment initiation and callbacks; do not assume it can retrieve an individual's M-PESA history.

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

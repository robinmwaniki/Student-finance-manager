# Kenyan payment and bank data integrations

**Status:** provider evaluation and safe import baseline. No live provider connection is enabled.

**Last reviewed:** 16 December 2026

## Provider capability and access matrix

| Provider | Verified capability | Sandbox / production position | Decision |
| --- | --- | --- | --- |
| Safaricom Daraja 3.0 | Official developer portal supports app registration and sandbox simulation. Its public catalogue includes M-PESA payment and account-related APIs such as C2B, transaction status and account balance. | Sandbox app creation is documented. Production onboarding, pricing and eligibility depend on the selected API and Safaricom approval; the public portal does not establish consumer-authorized access to a user's complete personal M-PESA history. | Do not treat STK Push, C2B, B2C, transaction status or account balance as a personal statement/history API. Keep user history ingestion on reviewed statement/SMS import unless Safaricom confirms a suitable product and authorization model. |
| KCB BUNI | Account Services and Transaction Services list account details, transaction query, transaction statement, status, reconciliation and notifications. | KCB says sandbox development is free and sandbox data is synthetic. Production requires a go-live request; production transaction charges follow KCB's tariff where applicable. KCB/VOOMA account eligibility applies to the consuming customer/business for production. | First candidate for a KCB-specific read/statement sandbox evaluation. Do not represent it as a universal bank aggregator or free production API. |
| Stanbic Developer Portal | Sandbox catalogue lists Account Mini Statements (last 20 transactions), Account Balance and transaction-status/notification products. | The mini-statement API is documented as OAuth-protected. Public sandbox material does not establish production access, customer consent terms, pricing or go-live eligibility for this application. | Secondary sandbox candidate only. Confirm production and customer authorization terms directly with Stanbic before implementation. |

## Official provider references

- Safaricom Daraja portal: https://developer.safaricom.co.ke/
- Safaricom Account Balance API: https://developer.safaricom.co.ke/apis/AccountBalance
- Safaricom C2B API: https://developer.safaricom.co.ke/apis/customer-to-business
- KCB BUNI developer portal: https://sandbox.buni.kcbgroup.com/devportal/
- KCB BUNI API catalogue: https://buni.kcbgroup.com/discover-apis
- KCB BUNI Getting Started: https://buni.kcbgroup.com/getting-started
- KCB BUNI FAQ (sandbox charges, production go-live and account eligibility): https://buni.kcbgroup.com/faqs/
- Stanbic API products: https://sandbox.stanbicbank.co.ke/product
- Stanbic Account Mini Statements API: https://sandbox.stanbicbank.co.ke/index.php/product/801/api/576

Provider capabilities and commercial terms can change. Re-check the official product page, tariff, eligibility and contract before enabling any provider in production.

## Integration boundary

The existing Laravel CSV/XLSX and M-PESA text import workflow remains the provider-independent baseline:

1. Parse a user-selected file or pasted message into normalized transaction candidates.
2. Keep the candidates in a short-lived, owner-bound preview.
3. Validate dates, descriptions, amounts and supported transaction types.
4. Require the user to review and confirm before writing income/expense records.
5. Use stable provider references or submission tokens for idempotency; never infer a posted transaction solely from an unverified callback.
6. Keep manual entry and existing imports available when a provider is down or disconnected.

A future provider adapter must return normalized candidate data and must not write directly to the ledger. The adapter boundary must isolate provider authentication, API transport, response validation, pagination, rate limits and provider-specific reference mapping from the ledger domain.

## Security and consent requirements

Before connecting a provider:

- Obtain explicit, purpose-specific consent and record when it was granted, its scope and when it was revoked.
- Request only read scopes needed for statement retrieval; payment initiation is a separate capability and consent.
- Store provider secrets and access/refresh tokens only in encrypted server-side storage or a dedicated secret manager. Never commit credentials, tokens, account numbers or customer data.
- Bind each connection to the authenticated owner and enforce owner scoping on every read, refresh, disconnect and import.
- Revoke local access immediately on disconnect; revoke remote tokens where the provider supports it.
- Authenticate callbacks using the provider's documented mechanism. Validate timestamps/signatures, enforce replay windows and persist unique provider event IDs before processing.
- Deduplicate transaction imports by provider reference with a safe fallback fingerprint; handle reversals and partial failures explicitly.
- Store only normalized fields needed for review. Do not retain raw SMS, notification bodies or complete provider payloads unless a documented, consented retention need exists.
- Never allow provider downtime to block manual transactions, offline drafts or statement imports.

## Deliberate non-goals for this phase

- No production bank or M-PESA account linking.
- No payment initiation, disbursement or automatic FX execution.
- No claim that sandbox access grants free production usage.
- No collection of M-PESA PINs, bank passwords, card security codes or unrelated SMS content.
- No credentials are requested or configured by this change.

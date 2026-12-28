# Kenyan payment and account-data provider assessment

**Research date:** 2026-12-28  
**Status:** public documentation reviewed; sandbox access and production onboarding not requested or configured.

## Decision summary

1. **Safaricom Daraja is suitable for merchant payment initiation and merchant-side reconciliation**, not a confirmed consumer M-PESA transaction-history feed. Do not build it as a personal M-PESA statement connector.
2. **KCB BUNI is suitable for sandbox exploration of payment rails and selected account-service integrations.** Its public catalogue describes forex, instant payment notifications, bill query, and account/customer validation. Public material reviewed does not establish a general personal-account transaction-history endpoint. Obtain written confirmation from KCB before designing a consumer bank-feed connector.
3. **CSV/Excel statement import and manual entry remain the universal baseline.** Imported rows stay pending drafts until the user reviews and confirms them.

## Capability and eligibility matrix

| Provider / capability | Publicly documented use | Sandbox | Production eligibility / fees | Fit for personal transaction-history import |
|---|---|---|---|---|
| Safaricom Daraja C2B / STK Push / Dynamic QR | Merchant-initiated customer payments to a PayBill/Till/merchant shortcode; callbacks report the merchant payment result | Daraja provides sandbox apps, test credentials and simulator flows | Go-live requires a live M-PESA PayBill/Till or B2C account and appropriate organization portal roles; production credentials follow Safaricom onboarding/approval. Applicable commercial terms must be confirmed with Safaricom | **No, not as a general consumer feed.** These APIs initiate or reconcile merchant transactions |
| Safaricom Daraja B2C / B2B | Organization-initiated disbursements and business transfers | Sandbox simulator and credentials | Requires an eligible business shortcode/account and assigned API operator roles; go-live onboarding required | **No.** Payment initiation is not customer statement access |
| Safaricom Transaction Status / Account Balance | Query status or balance for transactions/accounts belonging to an authorized organization shortcode | Sandbox support documented | Organization portal business roles and shortcode authorization required; API access/limits subject to Safaricom terms | **No.** It is merchant-scoped, not a user's personal wallet history |
| KCB BUNI payment APIs | P2P, C2B, B2B and B2C money movement across mobile-money and bank rails | Sandbox is free for development; test data is synthetic | BUNI FAQ says production consumers need a KCB or VOOMA account. Production credentials are requested after sandbox testing; applicable transaction charges follow KCB's published tariff | **Not by itself.** Payment initiation does not establish account-history access |
| KCB BUNI Account Services | Public overview lists forex, instant payment notifications, bill query, and account/customer validation | Sandbox APIs and Try Out tools are documented | KCB/VOOMA account required for production use; exact API subscription, approval and fees must be confirmed | **Unconfirmed.** Public catalogue reviewed does not explicitly list general account statements or historical transaction retrieval |
| KCB corporate i-Bank / host-to-host services | KCB describes account balances, statements, loan balances and ERP/host-to-host integration for corporate customers | Not established as a self-service BUNI consumer sandbox feature | Business account, signed solution request/onboarding and negotiated or tariff-based charges may apply; confirm with KCB | **Potential business-only route**, not a general consumer connector |

## Provider-specific findings

### Safaricom Daraja

- Daraja describes APIs for C2B, B2C and B2B and offers sandbox apps/simulator testing.
- The M-PESA Express/STK Push flow is merchant-initiated: the merchant requests payment, the customer confirms using their M-PESA PIN, and the callback reports the merchant payment outcome.
- Production onboarding documentation requires a live PayBill/Till or B2C account and organization-portal roles. Production credentials are issued after the go-live process.
- Safaricom's Account Balance documentation limits third-party queries to the organization's own shortcode. Transaction-status and organization-portal statement access are also merchant/operator workflows.
- Therefore, Daraja should be considered only for **merchant payment collection/disbursement and merchant reconciliation**. It must not be represented as permission to read a customer's personal M-PESA history.

Official references:
- [Daraja portal](https://developer.safaricom.co.ke/)
- [Getting started](https://developer.safaricom.co.ke/apis/GettingStarted)
- [Business to Customer](https://developer.safaricom.co.ke/apis/BusinessToCustomer)
- [M-PESA Express / STK Push](https://developer.safaricom.co.ke/apis/MpesaExpressSimulate)
- [Account Balance](https://developer.safaricom.co.ke/apis/AccountBalance)
- [Dynamic QR](https://developer.safaricom.co.ke/apis/DynamicQRCode)

### KCB BUNI

- BUNI's public site lists payment rails for P2P, C2B, B2B and B2C.
- Its Account Services overview lists forex, instant payment notifications, bill query, and account/customer validation. The public overview does not confirm a general-purpose personal transaction-history or statement API.
- BUNI's FAQ states sandbox development is free and uses synthetic test data. It also states production consumers need a KCB or VOOMA account and must request production credentials after sandbox testing.
- The FAQ directs developers to the KCB Bank Tariff for standard production charges where applicable. This is not evidence that every API call is charged, nor that production access is free.
- KCB separately describes corporate i-Bank/host-to-host services that can provide account balances and statements. These appear to be business onboarding products and should not be assumed to be available to an individual consumer through BUNI.

Official references:
- [BUNI overview and API categories](https://buni.kcbgroup.com/)
- [Discover APIs](https://buni.kcbgroup.com/discover-apis)
- [Getting started](https://buni.kcbgroup.com/getting-started)
- [BUNI FAQs](https://buni.kcbgroup.com/faqs)
- [KCB tariff guides](https://ke.kcbgroup.com/our-tariffs)
- [KCB corporate payment services](https://ke.kcbgroup.com/products/payment-services-corporate)
- [KCB corporate collections / direct integration](https://ke.kcbgroup.com/products/collections-services-corporate)

## Recommended implementation sequence

1. Keep statement upload/manual entry as the supported universal import path.
2. Build a provider adapter boundary only after a provider's exact data-access API and legal/contractual eligibility are confirmed.
3. Start with sandbox-only payment initiation or merchant callback experiments where a suitable merchant account exists; do not mix payment collection with personal transaction-history import.
4. For every provider connection, require explicit user consent, secure credential storage, revocation/disconnect, callback authentication, replay protection, idempotency, and reconciliation.
5. Normalize external data into pending import drafts. Never auto-post unverified provider events to the financial ledger.
6. Keep provider downtime isolated from manual entry, offline capture and normal ledger operations.

## Questions requiring provider confirmation

### Safaricom
- Is any officially supported API available to a consumer to retrieve their own M-PESA transaction history with explicit consent, distinct from merchant shortcode APIs?
- If so, what customer authorization, partner eligibility, commercial terms, scopes and data-retention requirements apply?

### KCB
- Does BUNI expose a historical account-transaction or statement API for individual KCB account holders, or only account services/notifications for subscribed business integrations?
- What are the required production account type, partner approval, consent model, API subscription and per-call/transaction charges?
- Can an individual customer authorize a third-party personal-finance application, or is the product restricted to business/ERP integrations?

Until written answers are received, no production provider credentials, live payment initiation, or bank/M-PESA history ingestion should be implemented.

# Expense capture and import tools

## Draft-first rule

Every capture method creates a reviewable draft. No SMS, receipt, voice transcript or barcode result is automatically written to the expense ledger. A user must review and submit the category, positive amount and transaction date. Confirmation writes through the existing user-owned expenses relationship and a stable submission token; the draft is then marked confirmed. Drafts expire after 24 hours.

## Capture methods

- **M-Pesa SMS:** Supports outgoing confirmation patterns such as sent-to, paid-to, buy-goods, paybill and till transactions. Incoming transfers and unsupported messages are rejected. The raw SMS is parsed in memory and is not stored; only candidate fields and a one-way fingerprint are retained.
- **Receipt OCR:** Uses the configured Gemini model when AI_PROVIDER=gemini and AI_API_KEY is configured. The user must explicitly consent to sending the selected image to the provider. Images are read from the temporary upload and are not saved to application storage. OCR output is a draft and must be verified.
- **Voice:** Uses browser SpeechRecognition when supported and permitted. The transcript is posted for draft parsing; raw audio is not uploaded or retained. If the browser does not support speech recognition or microphone permission is denied, the user can type the transcript or use the standard expense form.
- **Barcode:** Looks up product names and brand suggestions through the Open Food Facts v3 product-by-barcode endpoint. Requests use a descriptive User-Agent and bounded timeouts. Connection failures and HTTP 5xx responses receive one bounded retry; HTTP 429 is not immediately retried. Successful results are cached for 24 hours and not-found/error results for five minutes; every outbound attempt is counted against a shared application rate limiter capped below the provider's published 15 requests/minute/IP limit. Only the product name, optional brand and a broad editable “Groceries” category are used. The user can edit the product description, category and brand tag before confirmation; the reviewed description is saved on the expense record. No catalog price, nutrition value, package size, image, user identity, location or financial data is imported. Product descriptions are community-contributed and may be inaccurate; users enter the actual amount and date and confirm the draft. Attribution: Open Food Facts (https://world.openfoodfacts.org), data under ODbL; review the reuse terms (https://world.openfoodfacts.org/terms-of-use) before redistributing a derived database. This application does not bulk-copy or redistribute the catalog.
- **Webhook:** An optional per-user webhook credential can be generated from the capture page. The raw bearer token and signing secret are shown once. Store them in the trusted sender's secret manager.

## Signed webhook protocol

POST JSON to /api/expense-capture/mpesa-webhook with:
- Authorization: Bearer token
- X-Webhook-Timestamp: Unix timestamp in seconds (maximum five-minute clock skew)
- X-Webhook-Signature: lowercase hexadecimal HMAC-SHA256 of timestamp + dot + rawBody, using the signing secret
- JSON body: event_id (unique provider event ID) and sms (M-Pesa confirmation text)

The token identifies the user's credential. The HMAC authenticates the exact raw body and timestamp. On rotation, the previous token and secret remain valid for 24 hours to allow sender updates. Each user/event_id pair is accepted once; replays return a duplicate response. Raw webhook payloads are not stored, only an event ID and payload hash.

## Data retention and operations

- Drafts are user-scoped and expire after 24 hours. A user may discard a pending draft.
- No receipt image or raw audio is persisted by this feature.
- Webhook events retain only event IDs, SHA-256 payload hashes and receipt timestamps for replay protection.
- OCR requires server-side Gemini credentials. Barcode lookup requires outbound HTTPS access to Open Food Facts. Speech recognition requires a supported browser and microphone permission.
- All capture features have manual expense entry as a fallback.

## Open Food Facts integration

- Product lookup endpoint: `GET https://world.openfoodfacts.org/api/v3/product/{barcode}` with a restricted `fields` list. API v3 is the current recommended API; v2 is deprecated.
- Read requests do not require an API key. Every request identifies this application with a descriptive `StudentFinanceManager/1.0` User-Agent and the public project URL.
- The provider publishes a limit of 15 product-read requests per minute per IP. The application caps uncached outbound lookups at 14 per minute and the authenticated route has its own per-user/IP throttle. Successful lookups are cached for 24 hours; not-found and unavailable responses are negatively cached for five minutes. Connection failures and HTTP 5xx responses receive one bounded retry after a short delay; HTTP 429 is not retried immediately, to avoid worsening the provider's IP-based limit. Each actual outbound attempt consumes the shared rate budget. Request and connection timeouts are 5 and 2 seconds.
- The application requests only product name, brand and category tags. The provider's product record is community-contributed and can be missing, outdated or inaccurate. Users can edit every suggestion before confirming the draft.
- Camera detection runs in the browser. Video frames are not uploaded; only the decoded barcode digits are submitted to the application server.
- The expense capture UI attributes product data to [Open Food Facts](https://world.openfoodfacts.org). Open Food Facts states that its database is under the Open Database License (ODbL), individual database contents under the Database Contents License, and product images under CC BY-SA. This integration does not download or replicate the catalog; it fetches a small field selection for an individual barcode. Review the provider's current terms and ODbL obligations before materially expanding storage, redistribution or bulk reuse. The API usage form is recommended by the provider.
- Automated tests use mocked HTTP responses. For manual integration checks, follow the provider's guidance to use its staging deployment; no live product lookup is required in CI.

Official provider references:
- [API introduction, API versions, rate limits, User-Agent and licences](https://openfoodfacts.github.io/documentation/docs/Product-Opener/api/)
- [API v3 product lookup contract](https://openfoodfacts.github.io/documentation/docs/Product-Opener/v3/products/get-api-v3-product-code/)

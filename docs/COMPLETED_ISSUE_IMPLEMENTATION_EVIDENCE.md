# Completed issue implementation evidence

This page records the implementation and regression-test evidence for the completed work items below. It is an implementation traceability record, not a claim that public providers have uninterrupted uptime or that all upstream data is suitable for every commercial use.

## Completed issues

| Issue | Delivered behavior | Implementation evidence | Regression evidence |
| --- | --- | --- | --- |
| #239 — wallet amount consumer audit | Source-level inventory of wallet-affecting writers, amount readers, denomination assumptions, ownership/idempotency boundaries and Phase 2 blockers. Wallets remain KES-only; no ledger semantics or existing records are changed. | `docs/WALLET_AMOUNT_CONSUMER_AUDIT.md`; `docs/MULTI_CURRENCY_LEDGER_PLAN.md` | The audit maps existing characterization coverage for income/expense, imports, offline sync, recurring transactions, wallets/transfers, budgets, savings and reports. |
| #240 — Kenya macroeconomic indicators | Four annual World Bank indicators: GDP growth, unemployment, lending interest rate and personal remittances. Each series is independently validated, cached and rendered with year/unit/source context; partial provider failure does not hide healthy series. | `app/Services/KenyaEconomicIndicatorsService.php`; `app/Http/Controllers/MarketInformationController.php`; `resources/views/finance/market/economy.blade.php`; `routes/web.php` | `tests/Feature/KenyaEconomicIndicatorsTest.php` covers valid/sorted data, caching, partial failure, stale cache and malformed/unavailable payloads. |
| #242 — grocery barcode identity lookup | Optional server-side Open Food Facts lookup returns editable product identity suggestions only. It does not provide a purchase price or post a transaction. Manual expense entry remains independent of provider availability. | `app/Services/BarcodeLookupService.php`; `app/Services/ExpenseCaptureService.php`; `app/Http/Controllers/ExpenseCaptureController.php`; `routes/web.php` | `tests/Feature/BarcodeLookupServiceTest.php` and `tests/Feature/ExpenseCaptureWorkflowTest.php` cover provider response handling and the user-confirmed draft workflow. |
| #243 — Frankfurter reference-rate provider | Frankfurter v2 provides current and historical indicative reference rates, including KES/CBK coverage. The adapter preserves decimal strings, observation and retrieval timestamps, exact-pair semantics, caching, stale-rate acceptance and a latest-only fallback. Posted records are not revalued. | `app/Services/FrankfurterRateProvider.php`; `app/Services/CurrencyRateService.php`; `docs/CURRENCY_REFERENCE_RATES.md`; `docs/MULTI_CURRENCY_LEDGER_PLAN.md` | `tests/Feature/CurrencyRateProviderTest.php`, `tests/Feature/CurrencyConversionToolTest.php` and `tests/Feature/ExpenseCurrencyTest.php` cover KES, historical requests, malformed/unsupported responses, fallback, stale data and decimal-safe conversion. |
| #245 — country and currency reference catalog | Keyless country metadata is normalized to ISO country/currency codes, deduplicated, cached and served through an authenticated endpoint. A stale cache and bundled fallback keep the feature available when the provider is unavailable; Kenya remains present as KE/KES. | `app/Services/CountryReferenceService.php`; `app/Http/Controllers/CountryReferenceController.php`; `routes/web.php`; bundled `country_reference_fallback` configuration | `tests/Feature/CountryReferenceServiceTest.php` covers normalization, duplicate/invalid country codes, missing currency metadata, fresh/stale cache, bundled fallback and endpoint authentication. |

## Explicit boundaries retained

- The #239 audit is not approval to enable non-KES wallets. The documented import-preview float aggregation and other currency-separation work remain Phase 2 blockers.
- World Bank observations are annual and can be delayed or revised. They are economic context, not live quotes or personal financial recommendations.
- Open Food Facts data is community-contributed; its product identity is only a suggestion. The user must review it, and no catalog price is used as an expense amount.
- Frankfurter and the fallback provide indicative reference rates, not bank, cash-exchange, card or M-Pesa execution prices. Historical requests never use a latest-only fallback.
- Country metadata is reference data only. This work does not change wallet currency, transaction currency, balances or existing financial records.

## Related open work intentionally not closed here

- #244 — Kenya public-holiday provider selection still needs a verified hosted-service licensing decision and migration from the v3 endpoint before it can be marked complete.
- #246 — the existing CoinGecko panel is not the Coinbase Exchange implementation requested by the issue; commercial-use and access conditions need a separate decision before claiming completion.
- #248 and #249 — notification/SMS capture require a native Android companion or bridge. The Laravel PWA cannot read Android notifications or the SMS inbox.
- #266 and #267 — broader provider health auditing and the keyless-first policy remain open for any outstanding operational/provider-specific work beyond the implemented slices.

## Verification boundary

Automated tests use HTTP fakes for external services. They verify application contracts and failure handling, not live provider uptime. The on-demand `php artisan finance:check-providers` diagnostic is the separate point-in-time connectivity check; it is not part of normal CI and does not send user finance records or personal coordinates.

## Maintenance rule

When one of these integrations changes, update its service contract, regression tests and provider documentation together. Reopen or retain the related issue if a required behavior is removed or a documented limitation becomes an active defect. Do not treat a passing mocked test as live provider verification.

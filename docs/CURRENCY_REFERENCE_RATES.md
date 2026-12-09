# Currency reference rates

## Provider and contract

The currency tool and foreign-currency expense normalization use the public Frankfurter v2 API:

- API: `https://api.frankfurter.dev/v2`
- Pair endpoint: `GET /rate/{base}/{quote}`
- Optional historical observation: `?date=YYYY-MM-DD`
- Provider provenance: `?expand=providers`
- The server requests JSON with bounded 2-second connection and 5-second total timeouts. Requests contain only the selected currency pair and optional date; no user identity, transaction, budget or wallet data is sent.
- No API key, account or paid subscription is required. Frankfurter documents free commercial use, no monthly or daily quota, and abuse-prevention rate limiting; caching is encouraged. The public service has no SLA.
- Frankfurter says its blended rates are its own calculation, so underlying provider terms do not carry over to the blended output. Provider-specific endpoints and raw provider figures remain subject to each provider's terms. Attribution is not required, but the application displays the provider/source and observation date.
- Frankfurter v1 is deprecated in favour of v2. The v1 endpoint remains available, but new development should use v2.

## KES coverage

KES is supported by Frankfurter v2. The currency directory lists the Kenyan shilling from 1998 onward, and Frankfurter lists the Central Bank of Kenya (CBK) as a provider with observations from 2003 onward covering 22 currencies. CBK observations are indicative reference rates.

The application requests the exact base/quote pair. A 404/422 unsupported pair is returned as unavailable; the service does not silently change the requested base currency or substitute a different pair. The existing open.er-api provider is retained only as a clearly labelled latest-rate fallback when Frankfurter is temporarily unavailable, not when Frankfurter explicitly reports an unsupported pair/date.

## Data semantics

- Rates are indicative middle/reference rates, not executable FX quotes, cash/banknote rates, bank card rates, M-Pesa buy/sell prices or guaranteed settlement amounts.
- Sources publish once or a few times per day; Frankfurter's blended feed updates as provider observations arrive. A rate can differ from a bank or payment provider's offered price.
- Foreign-currency expenses request the reference rate for the expense's transaction date, not today's live rate. The converter can also request an optional historical date.
- Every quote stores its exact base and quote, decimal rate string, provider observation date, retrieval timestamp and source label.
- The UI displays observation date separately from retrieval time and labels provider values as reference rates.
- Historical requests are cached by base, quote and requested date. Latest quotes are cached separately by base and quote. The fallback provider is latest-only and is never used to answer a historical request.
- Successful latest and current-day quotes are cached for one hour; older historical quotes are cached for 30 days. Stale fallback snapshots are retained for seven days (latest/current day) or one year (older historical dates). A stale quote is not silently accepted when saving an expense; the user must explicitly accept it.
- If both public providers are unavailable and no exact stale quote exists, expense creation is blocked for that foreign-currency amount. Users can still enter KES expenses. The standalone converter also supports an explicitly user-entered manual rate, labelled as unverified.

## Decimal and ledger safety

- API decimal tokens are extracted from the raw JSON body and normalized as decimal strings; they are not first converted to PHP floats.
- `DecimalMathService` performs multiplication, rounding, comparison and display formatting with decimal-string arithmetic. Foreign-currency expense conversion and the converter do not use binary floating point.
- Expenses retain the original amount/currency and the exact rate, observation date (`exchange_rate_date`), retrieval timestamp (`exchange_rate_retrieved_at`), source and normalized KES amount used at posting time. Both snapshot columns are additive and nullable; historical rows are not backfilled or rewritten. The legacy `exchange_rate_updated_at` value is not reinterpreted as a retrieval timestamp.
- Changing a provider's latest rate never rewrites an existing expense, income record, wallet balance or historical snapshot.
- Wallets and ordinary transfers remain KES-only. This provider work does not enable non-KES wallet balances, foreign-currency income capture, cross-currency transfers or automatic revaluation.

## Future hand-off

Issue #178 owns immutable transaction conversion snapshots and full multi-currency ledger semantics. This reference-rate feature is only a rate-display/conversion adapter; do not treat it as authorization to change wallet currency or revalue historical transactions.

## Official references

- [Frankfurter v2 API, historical rates, provider expansion, caching, terms and limits](https://frankfurter.dev/)
- [Frankfurter currency directory](https://frankfurter.dev/currencies/)
- [Frankfurter provider directory](https://frankfurter.dev/providers/)
- [Central Bank of Kenya provider coverage](https://frankfurter.dev/providers/cbk/)
- [Frankfurter methodology](https://frankfurter.dev/methodology/)

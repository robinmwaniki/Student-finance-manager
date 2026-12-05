# Financial calculators and currency tools

## Loan and interest calculator

The loan calculator supports monthly, weekly and biweekly repayment periods, a principal, annual nominal interest rate and term from 1 to 360 months. It returns a rounded amortisation schedule with payment, principal, interest and remaining balance for each period. Balances and payments are rounded to cents. The final payment is adjusted to clear any remaining cent balance.

The estimate excludes lender fees, insurance, penalties, variable rates and lender-specific day-count conventions. It is an educational estimate, not a loan offer or financial recommendation.

## Bill splitting

The split calculator supports 1 to 100 participants and a 0–100% tip. The tip is calculated on the subtotal. The final amount is converted to integer cents and remainder cents are distributed one at a time to the first participants, ensuring the shares add up exactly to the total.

## Currency conversion and expense metadata

- Exchange rates use the public Frankfurter v2 single-pair endpoint over HTTPS. No API key, account or Composer package is required.
- Non-KES pairs use Frankfurter's blended central-bank and official-institution reference rates. Pairs involving KES explicitly request the Central Bank of Kenya (`cbk`) provider; unsupported CBK pairs are shown as unavailable rather than silently substituted with another provider.
- The converter supports an optional historical observation date. Latest quotes are cached for one hour; historical quotes are cached for 30 days. An exact-pair cached quote is retained for up to 30 days and is visibly marked stale if the provider is unavailable.
- Every conversion shows the provider, observation date and retrieval timestamp. If only a stale quote is available, the user must explicitly accept it before converting or saving a foreign-currency expense.
- The v2 response's decimal rate is retained as a string for money calculations. Conversion uses string-based decimal multiplication and half-up cent rounding, not binary floating-point arithmetic.
- Frankfurter data is provided without warranty. Its software is MIT-licensed, but the underlying rates remain subject to each source institution's terms. The CBK feed is labelled indicative; it is not a bank, M-Pesa, cash or executable FX quote. Frankfurter attribution is appreciated (https://frankfurter.dev/license/).
- If no rate is available, foreign-currency conversion is rejected gracefully; users can still record a KES expense.
- The supported list includes KES, USD, EUR, GBP, TZS, UGX, ZAR, AED, INR, CAD, AUD, JPY, CHF, CNY and NGN.
- The expense ledger's amount remains the KES-normalized value, so existing dashboards, budgets and reports continue to sum consistently in KES.
- Original amount, original currency, exchange rate, converted amount, provider timestamp and source are stored as metadata. Editing an expense through the existing KES editor resets its metadata to KES at a 1:1 rate. Historical rows with null currency metadata are treated as KES.

Rates are indicative reference rates and may differ from bank, card-network, M-Pesa or cash-exchange rates. Confirm the actual rate and fees with the provider before making a transaction.


## QR code generator

See [QR_GENERATOR.md](QR_GENERATOR.md) for the browser-local QR generator, payload restrictions, supported M-Pesa Paybill/Till reference format, download behaviour and privacy model. The QR generator is available at `/tools/qr` and does not submit payloads to the Laravel server.

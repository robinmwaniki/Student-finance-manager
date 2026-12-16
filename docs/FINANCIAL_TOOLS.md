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


## Public holiday and cryptocurrency reference widgets

- Kenya public holidays use the hosted Nager.Date REST API v4 endpoint `/api/v4/Holidays/KE/{year}`. The application validates dates and response fields, distinguishes national holidays from subdivision-specific holidays, caches successful results for seven days, and can show a cached result for up to 30 days when the provider is unavailable. Holiday dates are informational; verify official government notices before relying on them for legal, payroll or business decisions.
- Nager.Date's hosted API terms permit private and non-profit projects. Active sponsorship is required for commercial use, and the service disclaims availability and accuracy warranties. Do not use this free integration in a commercial deployment without confirming and satisfying the provider's current terms: https://nagerholidays.com/legal/termsofservice.
- Cryptocurrency reference prices use CoinGecko's public `/api/v3/simple/price` endpoint for Bitcoin and Ethereum in USD and KES. The app makes one server-side request, refreshes the cache every five minutes, and retains stale data for up to 24 hours when the provider is unavailable. No API key is sent by the application.
- Publicly displayed CoinGecko data must be attributed as **Powered by CoinGecko**. CoinGecko's free API is limited to non-commercial use; a paid plan is required for commercial public display. Do not launch or operate this free integration as part of a commercial service without first obtaining the appropriate plan and confirming the applicable terms: https://www.coingecko.com/en/api_terms and https://support.coingecko.com/articles/1043089972-what-are-the-differences-between-commercial-and-custom-licenses.
- Both widgets are informational only. Crypto prices do not create or update transactions, wallets, budgets or investment portfolios, and the application does not provide trading functionality or investment recommendations.

# Kenya macroeconomic indicators

The authenticated market page includes a read-only Kenya economic context panel powered by the public World Bank Indicators API. It requires no API key and does not read or modify a user's transactions, budgets, wallets or profile.

## Indicators

| Indicator | World Bank code | Unit | Frequency |
| --- | --- | --- | --- |
| GDP growth (annual) | `NY.GDP.MKTP.KD.ZG` | Percent | Annual |
| Unemployment, total (modeled ILO estimate) | `SL.UEM.TOTL.ZS` | Percent of labour force | Annual |
| Lending interest rate | `FR.INR.LEND` | Percent per year | Annual |
| Personal remittances received | `BX.TRF.PWKR.CD.DT` | Current US dollars | Annual |

## API and reliability

- Endpoint: `https://api.worldbank.org/v2/country/KEN/indicator/{indicator-code}`
- Query parameters: `format=json` and `per_page=35`.
- Requests are made server-side with bounded connection and total timeouts.
- Each indicator is fetched and cached independently for one day, with a seven-day stale fallback.
- A missing, malformed or failed series is shown as unavailable without hiding the other indicators.
- The response includes the indicator code, unit, source, annual observation year and retrieval timestamp.
- Historical observations are sorted by year; the latest available observation is displayed, not assumed to be the current calendar year.

## Interpretation and privacy

World Bank observations are annual, may be published with a reporting lag and can be revised. Remittances are displayed as a scale-formatted US-dollar amount; other indicators are percentages. These figures are general economic context, not live market data, personal forecasts, credit assessments or financial recommendations.

The integration sends only the fixed country code `KEN` and public indicator codes to the World Bank. It does not transmit user identity, precise location, transactions, budgets or account data. Provider failure does not block the finance application.

## Validation

The existing feature tests cover normalized and sorted observations, endpoint caching, partial series failure, per-series stale-cache fallback, malformed payloads and complete provider unavailability. Tests use mocked HTTP responses and do not call the live provider.

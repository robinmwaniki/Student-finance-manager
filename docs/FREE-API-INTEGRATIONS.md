# Free public API integrations

This document inventories public data providers used by Student Finance Manager. External data is informational and must never silently change a user's posted financial records.

## Kenya economic indicators — World Bank Indicators API

- Base URL: \`https://api.worldbank.org/v2\`
- Authentication: no API key or signup required.
- Country: Kenya (\`KEN\`).
- Response format: JSON (\`format=json\`).
- Data frequency: annual; publication is delayed and observations may be revised.
- Cache: one day for fresh data and up to seven days for last-known-good fallback.
- Personal data sent: none. Requests contain only country and public indicator codes.

| Indicator | Code | Unit |
| --- | --- | --- |
| GDP growth | \`NY.GDP.MKTP.KD.ZG\` | Annual % |
| Unemployment, modeled ILO estimate | \`SL.UEM.TOTL.ZS\` | % of labour force |
| Lending interest rate | \`FR.INR.LEND\` | % per year |
| Personal remittances received | \`BX.TRF.PWKR.CD.DT\` | Current US$ |

The market page labels the latest observation year and unit. Each series fails independently, so an unavailable indicator does not hide other available series. Cached observations are explicitly marked stale. These figures are economic context only, not a live feed, personal forecast, credit assessment or recommendation.

## Existing public data integrations

| Feature | Provider | Authentication / notes |
| --- | --- | --- |
| Kenya annual inflation and purchasing-power estimate | World Bank Indicators API | No key; annual data |
| Public holidays | Nager.Date | Public holiday endpoint; cached by year |
| Weather | Open-Meteo | No key for free non-commercial use; attribution required; free tier has published request limits |
| Location search | OpenStreetMap Nominatim | No key; use a descriptive User-Agent, cache results and respect the public service usage policy |
| Nearby banks and ATMs | OpenStreetMap Overpass API | No key; public community map data, subject to endpoint capacity and usage policy |
| Exchange-rate conversion | open.er-api.com | Open Access endpoint; cached and stale rates are explicitly surfaced |
| Cryptocurrency reference prices | CoinGecko | Public endpoint; provider availability and limits can change |
| Kenya finance headlines | Google News RSS | No API key; links open the publisher's story |
| Stock and commodity quotes | Alpha Vantage | Optional server-side key; widgets remain disabled when no key is configured |

## Provider operating rules

1. Keep all API calls server-side where credentials or provider policy require it.
2. Never put API keys in Blade templates, JavaScript, public config, logs or repository history.
3. Use bounded connection/request timeouts, response validation, caching and graceful stale/unavailable states.
4. Attribute each provider near the data it supplies and disclose whether values are annual, delayed, indicative or model-based.
5. Do not let a public API failure block income, expense, budget, wallet, savings or offline-sync workflows.
6. Do not use public reference rates to revalue posted transactions. FX snapshots and wallet currency changes remain governed by the multi-currency ledger rollout plan.
7. Review provider terms before commercial deployment. In particular, Open-Meteo's free hosted API is restricted to non-commercial use; use a suitable paid plan or another appropriately licensed provider if the product becomes commercial.
8. Treat provider content as untrusted input. Render text safely and validate outbound links.

## References

- [World Bank Indicators API documentation](https://datahelpdesk.worldbank.org/knowledgebase/articles/889392)
- [Open-Meteo terms and data licence](https://open-meteo.com/en/terms)
- [Frankfurter exchange-rate API](https://frankfurter.dev/)
- [Nager.Date project](https://github.com/nager/Nager.Date)

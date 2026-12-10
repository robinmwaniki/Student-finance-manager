# Keyless public API integrations

Assessment last reviewed: 2026-12-09. Recheck provider terms before material changes in deployment, monetization or usage volume.

This document records the current no-key public data providers used by Student Finance Manager and the conditions that apply to retaining them. All providers are optional enrichment: the authenticated finance application and financial ledger must continue to work when any external provider is unavailable.

"Keyless" describes authentication only. It does not mean unlimited use, a service-level agreement, unrestricted commercial use, or permission to redistribute provider data.

## Provider decision matrix

| Feature | Current provider / endpoint | Authentication in current implementation | Current decision | Important constraints and operational notes |
| --- | --- | --- | --- | --- |
| Kenya inflation and purchasing-power illustration | World Bank API, WDI indicator FP.CPI.TOTL.ZG | None | Retain | WDI is generally CC BY 4.0 unless dataset metadata says otherwise. Attribute the World Bank and check indicator metadata for third-party restrictions. Annual observations are not live economic data. |
| Kenya public holidays | Nager.Date REST API v3 | No key for hosted REST endpoint | Retain provisionally | The Nager.Date source-code repository is MIT-licensed; that does not by itself establish the complete terms/SLA for the hosted API or every returned dataset. Cache by year, validate dates and retain an offline/manual fallback strategy for critical calendar use. |
| Crypto reference prices | CoinGecko `/api/v3/simple/price` | Current code sends no key | Keep optional / verify current endpoint access | Public API limits vary with global demand. CoinGecko's current Demo plan uses an API key and does not include commercial rights; attribution alone does not grant commercial rights. Do not silently add a key or claim a commercial licence. If the no-key endpoint is throttled or restricted, show unavailable and leave the widget optional. |
| Currency reference rates | Frankfurter v2 blended provider rates (which may identify CBK among contributing sources); current-rate fallback: open.er-api.com v6 | None | Retain with explicitly limited fallback | Frankfurter is the primary provider for current and historical requests. When Frankfurter is unavailable, the application may use open.er-api.com only for latest/current rates; it does not substitute a different provider for historical-date requests or unsupported pairs. The fallback is an indicative reference quote, not a bank, card or M-Pesa execution price. Display the returned source and observation date, and preserve stale-rate acceptance. Recheck both providers' terms and availability before commercial reliance. |
| Country and currency metadata | countries.dev | None | Retain with bundled fallback | Keep ISO validation, limited-field requests and local fallback. Confirm upstream dataset attribution/terms before expanding stored or redistributed catalog data. |
| Grocery barcode identity lookup | Open Food Facts product API | No key; custom User-Agent | Retain for identity lookup only | Product database is ODbL: attribution and share-alike obligations may apply to derived databases. Endpoint-specific rate limits apply; search endpoints are limited and must not be used for search-as-you-type. Never use catalog prices as purchase prices. |
| Kenya finance headlines | Google News RSS | None | Retain cautiously | RSS availability and structure are not an uptime guarantee. Show short sanitized headlines with links to publishers; do not republish full articles or treat the feed as a stable commercial news API. |
| Weather | Open-Meteo forecast API | None in current code | Retain only for eligible non-commercial use unless commercial permission is obtained | The free API terms restrict use to non-commercial purposes and require CC BY 4.0 attribution. Commercial products/services should contact Open-Meteo or use a properly licensed alternative. Its public service has no SLA and may throttle shared hosting IPs. Display visible "Weather data by Open-Meteo" attribution. |
| Geocoding | Public Nominatim endpoint | None; identifying User-Agent is sent | Retain only for low-volume, end-user initiated searches | Public Nominatim policy sets an absolute maximum of 1 request/second per application, requires an identifying User-Agent or Referer and attribution, prohibits autocomplete and systematic/bulk queries, and expects caching. The application caches successful and unsuccessful lookup results for 7 days and uses a shared cache lock plus a minimum 1-second gap between outbound requests. This is application-wide pacing only when the configured cache backend is shared across instances. |
| Nearby banks and ATMs | Public Overpass API + OpenStreetMap data | None | Retain for low-volume use; monitor capacity | Public Overpass instances are shared community infrastructure, can shed load and have instance-specific quotas. The application rounds search coordinates to 4 decimal places, caches successful results for 15 minutes and retains stale results for up to 6 hours. Continue to use bounded query areas, conservative timeouts, backoff and explicit stale/unavailable states. Attribute OpenStreetMap and comply with ODbL when publicly displaying or redistributing data. |
| Stock and commodity references | Alpha Vantage Global Quote / WTI / BRENT | Optional server-side `ALPHA_VANTAGE_API_KEY` | Keep disabled unless explicitly configured | Not keyless. Do not add a credential by default. Commodity series are monthly and must not be described as live prices; stock data may be delayed. |
| Routing / distance (candidate only) | OSRM public demo server | No key on public demo | Do not adopt as a production dependency | Public demo capacity is not a production SLA. Evaluate a self-hosted instance or a provider with terms and capacity appropriate to the deployment before adding a user-facing feature. |
| Sunrise / sunset (candidate only) | Sunrise-Sunset API | No key advertised | No current feature need | Do not add until a concrete user-facing requirement exists; verify endpoint terms, attribution, accuracy semantics and rate limits first. |

## Key policy conclusions

1. Do not replace a working provider solely because another no-key API exists.
2. Do not treat a source-code repository licence as the licence for a hosted API, dataset or service.
3. Do not treat "no API key" as evidence of commercial-use permission. Open-Meteo's free API is explicitly non-commercial; CoinGecko's current Demo plan requires a key and does not include commercial rights.
4. Where terms are unclear, keep the integration optional and seek clarification before commercial use or broad redistribution.
5. Do not add API keys, paid accounts or new Render secrets as part of this policy work.
6. A public provider outage, 429, malformed response or stale cache must never block income, expense, budget, savings, reports or manual transaction entry.
7. Do not send transaction records, budgets, balances, account credentials, names or email addresses to external providers. Location requests must remain user-initiated and data-minimized.
8. Do not label annual, monthly, delayed, historical or indicative values as real-time or executable prices.
9. The open.er-api.com currency fallback is limited to current/latest reference quotes. It is not used for historical observations, and it must not be described as a guaranteed Frankfurter or CBK quote.

## Operational requirements

- Keep provider calls behind Laravel services/adapters; do not call privileged providers directly from Blade/browser code.
- Use bounded connect/total timeouts, schema validation, conservative retries with backoff, cache TTLs and explicit fresh/stale/unavailable states.
- Respect provider-specific rate limits across all users of the deployed application, not merely per browser session.
- Cache geocoding and nearby-place responses where permitted; do not implement Nominatim autocomplete or bulk geocoding.
- Nominatim's shared pacing depends on the application's cache backend being shared across all running instances. Reassess this before horizontal scaling or changing cache drivers.
- Keep OpenStreetMap attribution visible wherever its data is publicly displayed; link the attribution to the OSM copyright/licence page.
- Show provider name, observation timestamp/date and stale status for public reference data.
- Treat the current inventory as a point-in-time assessment. Recheck upstream terms and limits before changing provider, deployment scale, monetization or data redistribution.

## Existing integrations

The World Bank, Nager.Date, CoinGecko, Open Food Facts, Google News RSS, Open-Meteo, Nominatim, Overpass, Frankfurter, open.er-api.com and countries.dev integrations already exist in the application. This consolidated policy must extend rather than duplicate those services.

## On-demand provider diagnostics

Run `php artisan finance:check-providers` when investigating external integrations. This command checks connectivity and a basic response contract for Nominatim, Open-Meteo, Overpass, World Bank, Nager.Date, CoinGecko, Google News RSS, countries.dev, Frankfurter and Open Food Facts. It uses a generic Nairobi test location, does not use account/user coordinates or financial data, and does not write to the database. Alpha Vantage is checked for credential presence only; the key value is never displayed and no Alpha Vantage request is sent. The diagnostic checks a KES-to-USD Frankfurter reference rate and separately checks the open.er-api.com latest KES-rate endpoint. These are independent point-in-time connectivity checks; they do not prove every currency pair or historical date is available.

The command is deliberately not scheduled and is not part of normal CI because public providers can throttle or be temporarily unavailable. A successful check is a point-in-time connectivity/schema signal, not proof of the full browser UI, permission to use a provider commercially, or an uptime guarantee.

## Official provider references

- Open-Meteo terms: https://open-meteo.com/en/terms
- Open-Meteo pricing and commercial-use licence: https://open-meteo.com/en/pricing
- Open-Meteo data licence and attribution: https://open-meteo.com/en/license
- Nominatim public-server usage policy: https://operations.osmfoundation.org/policies/nominatim/
- OpenStreetMap copyright and ODbL attribution: https://www.openstreetmap.org/copyright
- OpenStreetMap Foundation attribution guidelines: https://osmfoundation.org/wiki/Licence/Attribution_Guidelines
- Overpass API public-instance guidance: https://wiki.openstreetmap.org/wiki/Overpass_API
- Overpass API shared-capacity guidance: https://dev.overpass-api.de/overpass-doc/en/preface/commons.html
- World Bank dataset terms: https://www.worldbank.org/ext/en/legal/terms-conditions/datasets
- World Bank public dataset licences: https://datacatalog.worldbank.org/public-licenses
- CoinGecko API pricing and plan details: https://www.coingecko.com/en/api/pricing
- CoinGecko commercial licence FAQ: https://support.coingecko.com/articles/1043089972-what-are-the-differences-between-commercial-and-custom-licenses
- Open Food Facts API documentation and limits: https://openfoodfacts.github.io/documentation/docs/Product-Opener/api/
- Open Food Facts data reuse conditions: https://support.openfoodfacts.org/help/en-gb/12-api-data-reuse/94-are-there-conditions-to-use-the-api
- Nager.Date source repository and licence: https://github.com/nager/Nager.Date
- Frankfurter API and terms: https://frankfurter.dev/
- open.er-api.com API documentation: https://www.exchangerate-api.com/docs/free

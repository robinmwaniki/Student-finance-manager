# Kenya and market information widgets

## Provider and data handling

## Public-holiday provider migration gate

The current holiday widget still requests Nager.Date Community API v3. The official project lists Community API v4 as supported and v3 end of life as 2027-01-31. V4 changes the endpoint path order and response field names. The repository's MIT source-code licence does not establish the hosted API's commercial-use terms; the official .NET client separately states that commercial use requires sponsorship, but this is not explicit confirmation of the hosted REST API terms. Keep the current integration provisional and do not migrate the hosted provider for a commercial end-user service until its terms are confirmed in writing. See `docs/KEYLESS_PUBLIC_APIS.md` and issue #244.

Holiday data is informational only. It must not create, move, or modify financial transactions or recurring schedules automatically.


The market page loads each information section asynchronously. Provider outages do not block the authenticated finance application or the market page shell. Responses show the provider, data timestamp or observation year, and stale-cache state where applicable.

| Widget | Provider | Key | Cache / freshness |
| --- | --- | --- | --- |
| Kenya inflation history | World Bank indicator FP.CPI.TOTL.ZG | None | 1 day fresh; 7 days stale fallback |
| Kenya public holidays | Nager.Date Community API v3 (v4 successor available; migration gated by hosted-service terms review) | None | 7 days fresh; 30 days stale fallback |
| Cryptocurrency reference prices | CoinGecko simple price | None | 5 minutes fresh; 24 hours stale fallback |
| Stock watch | Alpha Vantage Global Quote | Optional ALPHA_VANTAGE_API_KEY | 6 hours fresh; 7 days stale fallback |
| Commodity references | Alpha Vantage WTI and Brent monthly series | Optional ALPHA_VANTAGE_API_KEY | 12 hours fresh; 14 days stale fallback |
| Kenya finance news | Google News RSS search | None | 30 minutes fresh; 24 hours stale fallback |
| Weather | Open-Meteo | None | 15 minutes fresh; 3 hours stale fallback |
| Nearby banks and ATMs | Nominatim + Overpass / OpenStreetMap | None | Geocoding: 7 days; nearby results: 15 minutes fresh, 6 hours stale |

Stock and commodity quotes are optional and disabled when no server-side Alpha Vantage key is configured. The application does not require external providers to load core finance pages.

## Location privacy and provider handling

- The market and dashboard pages do not request geolocation on load.
- Browser geolocation is invoked only from an explicit “Use my location” button click, after which the browser asks the user for permission.
- A manual town, estate or landmark search is also available and is sent to Nominatim only after form submission.
- Coordinates are used for the immediate weather or nearby-place request and are not written to user records.
- Weather cache keys use coordinates rounded to two decimal places and expire after 15 minutes; stale weather is retained for up to 3 hours.
- Successful and unsuccessful manual geocoding lookups are cached for 7 days. Nominatim requests are serialized through a shared cache lock and paced at least one second apart. No autocomplete or bulk geocoding is performed.
- Nearby search is limited to banks and ATMs within a 3 km radius. Coordinates are rounded to four decimal places for the nearby cache key; results are cached for 15 minutes with a stale fallback of up to 6 hours. This cache is operational cache data, not a user profile or finance record.
- OpenStreetMap coverage may be incomplete or stale; confirm details with the provider.
- Open-Meteo requires visible attribution and its free API terms are limited to non-commercial use. Obtain permission or use a suitably licensed provider before using the free endpoint in a commercial product/service.

## Inflation and purchasing power

The inflation chart uses annual Kenya consumer-price inflation observations from the World Bank. The purchasing-power calculator compounds the latest available annual inflation rate over the selected number of years. It is an illustration that holds the latest rate constant, not a forecast.

## Market and news disclaimers

- Crypto and stock prices are indicative provider data and can change quickly. Stock quotes may be delayed and markets may be closed.
- Commodity values are monthly reference series, not live trading quotes.
- Currency is shown as supplied by the provider (USD for Alpha Vantage commodities and stocks; USD and KES for crypto).
- News headlines and links are external publisher content. External text is stripped of markup and inserted into the page as text; links open separately with safe browsing attributes.
- None of these widgets is a source for financial transactions, investment advice or a guaranteed executable price.
- Weather data is model-based and may differ from local observations.

## Currency reference rates

The currency converter uses Frankfurter v2 as its primary provider for current and historical reference rates. Frankfurter's response may identify the Central Bank of Kenya (CBK) among the contributing providers for a blended quote; the application reports the source metadata returned by the provider.

If Frankfurter is unavailable, the application may use open.er-api.com v6 for a latest/current reference quote only. This fallback is not used for historical-date requests and does not override an unsupported currency pair. Both sources provide indicative reference data, not executable bank, card or M-Pesa rates. The returned observation date and source are retained with the quote; older observations may require explicit user acceptance.

## Operations

Set ALPHA_VANTAGE_API_KEY in the server environment to enable stock and commodity widgets. Do not expose the key in Blade, JavaScript or browser requests. Clear the Laravel configuration cache after changing provider credentials.

## Country reference catalog

The authenticated `/market/countries` endpoint returns normalized ISO country codes, currency metadata, flags, languages, calling codes and time zones from countries.dev. It is cached for one day with a 30-day stale fallback. The source data attribution is GeoNames (CC BY 4.0). The endpoint does not perform IP geolocation or update user preferences.

## On-demand provider diagnostics

Run `php artisan finance:check-providers` to check current connectivity and basic response shapes across the keyless providers, including the weather geocoder and forecast endpoint. The diagnostic uses a generic Nairobi coordinate/location, never a user's coordinates or financial data, and does not modify application records. Alpha Vantage is checked for configuration presence only; its secret is never printed or sent. The currency diagnostic checks a KES-to-USD Frankfurter reference rate and the open.er-api.com latest KES-rate endpoint separately. This does not prove every pair or historical date is available. Do not schedule this command as part of routine CI or every page request: provider throttling and outages must not make the core application or CI unreliable. The result is a point-in-time check, not an SLA or a complete browser-level test.

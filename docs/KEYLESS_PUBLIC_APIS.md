# Keyless public API integrations

This document records the no-key public data providers used by Student Finance Manager. All providers are optional enrichment: the authenticated finance application and the financial ledger must continue to work when any external provider is unavailable.

## Provider inventory

| Feature | Provider | Authentication | Cache / fallback | Data boundary |
| --- | --- | --- | --- | --- |
| Kenya inflation and purchasing-power illustration | World Bank API, indicator FP.CPI.TOTL.ZG | None | 1 day fresh; 7 days stale | Public annual macroeconomic observations only |
| Kenya public holidays | Nager.Date | None | 7 days fresh; 30 days stale | Public holiday dates; never changes transactions |
| Crypto reference prices | CoinGecko simple-price endpoint | No key for the public endpoint | 5 minutes fresh; 24 hours stale | Informational quotes only; no exchange accounts or trading |
| Currency reference rates | Frankfurter v2; CBK provider for KES pairs | None | Exact pair/date cache; stale fallback | Indicative reference rates only; no automatic ledger revaluation |
| Country and currency metadata | countries.dev | None | 1 day fresh; 30 days stale | ISO country/currency metadata only |
| Grocery barcode identity lookup | Open Food Facts | None; descriptive User-Agent supplied | No persistent price data | Product name/brand only; never uses catalog price as purchase price |
| Kenya finance headlines | Google News RSS | None | 30 minutes fresh; 24 hours stale | External headlines and publisher links |
| Weather | Open-Meteo | None | 15 minutes fresh; 3 hours stale | User-initiated location only |
| Nearby banks and ATMs | Nominatim + Overpass / OpenStreetMap | None | User-initiated; no stored location history | Coordinates are not persisted |

## Currency provider behavior

Frankfurter is attempted for pairs it supports. The service validates the requested quote before accepting it. For KES pairs, the request asks Frankfurter v2 to use its CBK provider where supported. The current `CurrencyRateService` does not call `open.er-api.com` or another secondary provider. If the requested pair is unsupported or the live request fails, only an exact-pair cached value may be returned; otherwise the quote is unavailable. Do not document or rely on an Open Access fallback unless it is separately implemented and tested. Rates are informational and never authorize foreign-currency wallet writes.

## Country metadata

The country catalog is fetched from countries.dev using a limited field list. Responses are normalized, invalid ISO alpha-2 codes are discarded, duplicate country codes are ignored, and currency codes are checked for ISO 4217 shape and a display name. The live catalog is cached for one day with a 30-day stale fallback. If both the provider and stale cache are unavailable, a small bundled ISO reference subset is returned, including Kenya (KE/KES) and commonly used countries. This subset is a resilience fallback, not a replacement for the full catalog. Source attribution identifies GeoNames data under CC BY 4.0; see https://creativecommons.org/licenses/by/4.0/ and https://www.geonames.org/.

The country endpoint is authenticated and does not use IP geolocation. It does not infer a user's country or change account preferences.

## Operational and privacy rules

- No provider API keys, account registrations, paid plans, or new environment secrets are required for these integrations.
- Provider calls use bounded connection and total timeouts.
- Validate response shape before returning data; never trust provider payloads as HTML.
- Cache public reference data and expose stale/unavailable states.
- Never send transaction records, account identifiers, balances, names, email addresses, or other user financial data to public providers.
- Do not persist a provider's product catalog price as an expense amount.
- Public data is informational and may be incomplete, delayed, revised, or unavailable.
- Review provider terms and attribution before changing hosting or commercial-use context.

## Existing integrations

The World Bank, Nager.Date, CoinGecko, Open Food Facts, Google News RSS, Open-Meteo and OpenStreetMap integrations already exist in the application. This consolidated API work must extend rather than duplicate those services.

## On-demand provider diagnostics

Run `php artisan finance:check-providers` when investigating external integrations. This command checks connectivity and a basic response contract for Nominatim, Open-Meteo, Overpass, World Bank, Nager.Date, CoinGecko, Google News RSS, countries.dev, Frankfurter and Open Food Facts. It uses a generic Nairobi test location, does not use account/user coordinates or financial data, and does not write to the database. Alpha Vantage is checked for credential presence only; the key value is never displayed and no Alpha Vantage request is sent. The command is deliberately not scheduled and is not part of normal CI because public providers can throttle or be temporarily unavailable. A successful check is a point-in-time connectivity/schema signal, not proof of the full browser UI or a provider uptime guarantee.

# financial-instrument-api

A simple API to get the closing price of a stock or ETF, identified by its ISIN and trading
place, for the latest trading day or any past date - using [Yahoo Finance](https://finance.yahoo.com)'s
unofficial endpoints, with a MariaDB cache so the same (ticker, date) combination is never
fetched twice.

Historical prices (a specific past date) are cached forever, since they're immutable. "Today"'s
price is cached too, but only for 2 hours at a time, since it's still moving during the trading
day - see `App::TODAY_PRICE_CACHE_TTL_SECONDS`.

This API only returns prices in their **native trading currency** - it does not perform currency
conversion. Convert the result yourself (e.g. via a currency conversion service such as
[currency-api](https://github.com/PierreMiniggio/currency-api)) if you need it in a different
currency.

## Endpoint

* `GET /price/{isin}?place={place}` - Latest closing price of `{isin}`, on the exchange
  identified by `{place}`.
* `GET /price/{isin}?place={place}&date=YYYY-MM-DD` - Closing price on the given date instead
  (or the last trading day before it, if the date itself wasn't a trading day).
* `GET /openapi` - Interactive API documentation (Swagger UI), served from an inline OpenAPI 3.0
  spec.

`{isin}` must be a 12-character ISIN code (e.g. `LU1681044480`).

`place` is required, and disambiguates which listing of the ISIN to use when the same instrument
is listed on several exchanges. It matches the "Place boursière" / "Lieu d'exécution" codes used
by Degiro exports. Currently known codes, mapped in `App::EXCHANGE_BY_PLACE`:

| Degiro place code | Exchange              | Yahoo exchange code |
|--------------------|------------------------|----------------------|
| `EPA`               | Euronext Paris         | `PAR`                |
| `NSY`               | NYSE                   | `NYQ`                |
| `NDQ`               | Nasdaq                 | `NMS`                |

Add a new row here (and in `App::EXCHANGE_BY_PLACE`) whenever a new place code is encountered:
search the ISIN via `/v1/finance/search?q={isin}` and read the `exchange` value of the quote
that matches where the instrument was actually traded.

If no Yahoo listing is found for the requested `place`, the response falls back to whichever
listing Yahoo *does* have for that ISIN, and adds a `note` field so the caller knows the price
may come from a different exchange than requested (the underlying instrument - and therefore its
value - is the same either way, but the price can differ slightly from one listing to another).

### Examples

```
GET /price/LU1681044480?place=EPA
{"isin":"LU1681044480","place":"EPA","ticker":"AASI.PA","date":"2026-07-16","price":42.31,"currency":"EUR"}

GET /price/US0846707026?place=NSY&date=2021-06-27
{"isin":"US0846707026","place":"NSY","ticker":"BRK-B","date":"2021-06-25","price":278.38,"currency":"USD"}
```

(Note the second example: 2021-06-27 was a Sunday, so the price returned is that of the last
trading day before it, Friday 2021-06-25.)

## Setup

1. `composer install`
2. `cp config.example.php config.php` and fill in your DB credentials
3. Run the migration below on your database
4. Point your webserver's document root to `public/`, or use the provided `.htaccess` with Apache

## Migration

```sql
CREATE TABLE `security_ticker` (
  `id` int(11) NOT NULL,
  `isin` varchar(12) NOT NULL,
  `place` varchar(16) NOT NULL,
  `yahoo_ticker` varchar(32) NOT NULL,
  `currency` char(3) NOT NULL,
  `resolved_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `security_ticker`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `isin_place` (`isin`, `place`);

ALTER TABLE `security_ticker`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

CREATE TABLE `security_price` (
  `id` int(11) NOT NULL,
  `yahoo_ticker` varchar(32) NOT NULL,
  `price_date` date NOT NULL,
  `price` decimal(20,6) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `security_price`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ticker_price_date` (`yahoo_ticker`, `price_date`);

ALTER TABLE `security_price`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
```

`currency` lives on `security_ticker` rather than `security_price`, since a given listing is
always quoted in the same currency - it's a property of the ticker, not of a price on a given
day. `created_at` on `security_price` doubles as "last refreshed at": it's bumped on every write
(including updates to an existing row), which is what the 2-hour TTL for "today"'s price is
measured against.

## How ticker resolution works

1. Look up `(isin, place)` in `security_ticker`. If found, no network call is needed at all.
2. Otherwise, call Yahoo's `/v1/finance/search?q={isin}` endpoint, which returns every listing
   Yahoo knows for that ISIN (symbol + exchange code).
3. Pick the candidate whose exchange code matches `place` (via `App::EXCHANGE_BY_PLACE`). If none
   matches, fall back to the first candidate returned, and flag the response with a `note`.
4. Fetch the price once via the `chart` endpoint (this also returns the currency), then store
   both the ticker and currency in `security_ticker` for next time, and the price in
   `security_price`.

## A note on Yahoo Finance's unofficial API

This project calls Yahoo Finance's unofficial `search` and `chart` endpoints - there's no
official public API or key for this. These endpoints have worked reliably in practice and are
widely used by other open-source projects (e.g. `yfinance`), but Yahoo could change or restrict
them without notice. The database cache limits the practical impact of that: a given
(isin, place) resolution and a given (ticker, date) price are each only ever fetched once.

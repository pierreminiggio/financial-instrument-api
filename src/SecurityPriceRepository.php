<?php

namespace App;

use PierreMiniggio\DatabaseFetcher\DatabaseFetcher;

class SecurityPriceRepository
{
    private const TABLE = 'security_price';

    public function __construct(private DatabaseFetcher $fetcher)
    {
    }

    /**
     * Looks up a cached price for the given ticker and date.
     *
     * @return float|null Null if no row is cached for that combination yet.
     */
    public function findCachedPrice(string $ticker, string $date): ?float
    {
        $rows = $this->fetcher->query(
            $this->fetcher
                ->createQuery(self::TABLE)
                ->select('price')
                ->where('yahoo_ticker = :yahoo_ticker AND price_date = :price_date')
            ,
            [
                'yahoo_ticker' => $ticker,
                'price_date' => $date
            ]
        );

        if (! $rows) {
            return null;
        }

        return (float) $rows[0]['price'];
    }

    /**
     * Same as findCachedPrice(), but also returns how long ago the row was last written - used
     * to apply a TTL to "today" price lookups (see App::TODAY_PRICE_CACHE_TTL_SECONDS), since
     * unlike a past date's price, today's isn't immutable and shouldn't be cached forever.
     *
     * The age is computed in SQL (UTC_TIMESTAMP() - created_at) rather than in PHP, so it isn't
     * thrown off by any clock difference between the web server and the database server.
     *
     * @return array{price: float, ageSeconds: int}|null Null if no row is cached for that
     *                                                     combination yet.
     */
    public function findCachedPriceWithAge(string $ticker, string $date): ?array
    {
        $rows = $this->fetcher->rawQuery(
            'SELECT price, TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) as age_seconds '
                . 'FROM `' . self::TABLE . '` '
                . 'WHERE yahoo_ticker = :yahoo_ticker AND price_date = :price_date',
            [
                'yahoo_ticker' => $ticker,
                'price_date' => $date
            ]
        );

        if (! $rows) {
            return null;
        }

        return [
            'price' => (float) $rows[0]['price'],
            'ageSeconds' => (int) $rows[0]['age_seconds']
        ];
    }

    /**
     * Stores the price for the given ticker and date. Safe to call even if another request
     * already cached the same combination in the meantime, since the row is updated instead of
     * duplicated on a unique key conflict.
     *
     * created_at is refreshed on conflict too (not just on first insert), since it doubles as
     * "last refreshed at" for the TTL check in findCachedPriceWithAge().
     */
    public function storePrice(string $ticker, string $date, float $price): void
    {
        $this->fetcher->exec(
            $this->fetcher
                ->createQuery(self::TABLE)
                ->insertInto(
                    'yahoo_ticker, price_date, price',
                    ':yahoo_ticker, :price_date, :price'
                )
                ->onDuplicateKeyUpdate('price = :price, created_at = UTC_TIMESTAMP()')
            ,
            [
                'yahoo_ticker' => $ticker,
                'price_date' => $date,
                'price' => $price
            ]
        );
    }
}

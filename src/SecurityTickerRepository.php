<?php

namespace App;

use PierreMiniggio\DatabaseFetcher\DatabaseFetcher;

class SecurityTickerRepository
{
    private const TABLE = 'security_ticker';

    public function __construct(private DatabaseFetcher $fetcher)
    {
    }

    /**
     * Looks up a cached ticker resolution for the given ISIN + place. Once an (isin, place) pair
     * has been resolved, it never needs resolving again - a given listing doesn't move exchange.
     *
     * @return array{ticker: string, currency: string}|null Null if not resolved yet.
     */
    public function findCachedTicker(string $isin, string $place): ?array
    {
        $rows = $this->fetcher->query(
            $this->fetcher
                ->createQuery(self::TABLE)
                ->select('yahoo_ticker, currency')
                ->where('isin = :isin AND place = :place')
            ,
            [
                'isin' => $isin,
                'place' => $place
            ]
        );

        if (! $rows) {
            return null;
        }

        return [
            'ticker' => $rows[0]['yahoo_ticker'],
            'currency' => $rows[0]['currency']
        ];
    }

    /**
     * Stores the resolved ticker + currency for the given ISIN + place. Safe to call even if
     * another request already resolved the same pair in the meantime, since the row is updated
     * instead of duplicated on a unique key conflict.
     */
    public function storeTicker(string $isin, string $place, string $ticker, string $currency): void
    {
        $this->fetcher->exec(
            $this->fetcher
                ->createQuery(self::TABLE)
                ->insertInto(
                    'isin, place, yahoo_ticker, currency',
                    ':isin, :place, :yahoo_ticker, :currency'
                )
                ->onDuplicateKeyUpdate('yahoo_ticker = :yahoo_ticker, currency = :currency')
            ,
            [
                'isin' => $isin,
                'place' => $place,
                'yahoo_ticker' => $ticker,
                'currency' => $currency
            ]
        );
    }
}

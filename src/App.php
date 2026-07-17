<?php

namespace App;

use PierreMiniggio\DatabaseConnection\DatabaseConnection;
use PierreMiniggio\DatabaseFetcher\DatabaseFetcher;
use PierreMiniggio\DatabaseFetcher\Exception\DatabaseFetcherException;

class App
{
    private const PRICE_ENDPOINT = 'price';
    private const OPENAPI_ENDPOINT = 'openapi';

    // "Today" price lookups are cached too (unlike historical ones, not forever): this bounds
    // how stale a served "today" price can be, while still sparing Yahoo from being hit on
    // every single request for a popular ticker.
    private const TODAY_PRICE_CACHE_TTL_SECONDS = 7200; // 2 hours

    /**
     * Maps a Degiro "Place boursière" / "Lieu d'exécution" code to the exchange code Yahoo
     * Finance uses in its search results, so a search result can be matched against the place
     * the caller actually asked for instead of blindly taking the first result.
     *
     * Extend this list as new places are encountered - each entry only needs to be added once,
     * confirmed against a real Yahoo search result (see project README for how these three were
     * verified).
     */
    private const EXCHANGE_BY_PLACE = [
        'EPA' => 'PAR', // Euronext Paris
        'NSY' => 'NYQ', // NYSE
        'NDQ' => 'NMS', // Nasdaq
    ];

    public function run(string $path, ?string $queryParameters): void
    {
        header('Content-Type: application/json');

        $trimmedPath = trim($path, '/');

        if ($trimmedPath === self::OPENAPI_ENDPOINT) {
            $this->renderOpenApiDoc();

            return;
        }

        $segments = explode('/', $trimmedPath);

        if (count($segments) === 2 && $segments[0] === self::PRICE_ENDPOINT) {
            $this->handlePriceRequest($segments[1], $queryParameters);

            return;
        }

        http_response_code(404);
    }

    private function handlePriceRequest(string $rawIsin, ?string $queryParameters): void
    {
        $isin = strtoupper(trim($rawIsin));

        if (! $this->isValidIsin($isin)) {
            http_response_code(400);
            echo json_encode(['message' => 'isin must be a 12-character ISIN code, e.g. LU1681044480']);

            return;
        }

        parse_str(ltrim($queryParameters ?? '', '?'), $parsedQuery);

        $requestedDate = $this->getRequestedDate($parsedQuery);

        if ($requestedDate === false) {
            http_response_code(400);
            echo json_encode(['message' => 'date must be in YYYY-MM-DD format']);

            return;
        }

        $place = isset($parsedQuery['place']) && is_string($parsedQuery['place'])
            ? strtoupper(trim($parsedQuery['place']))
            : null;

        if ($place === null || $place === '') {
            http_response_code(400);
            echo json_encode(['message' => 'place is required, e.g. EPA, NSY, NDQ']);

            return;
        }

        $expectedExchange = self::EXCHANGE_BY_PLACE[$place] ?? null;

        if ($expectedExchange === null) {
            http_response_code(400);
            echo json_encode([
                'message' => 'Unknown place code: ' . $place
                    . '. Known codes: ' . implode(', ', array_keys(self::EXCHANGE_BY_PLACE))
                    . '. Add a mapping in App::EXCHANGE_BY_PLACE once the matching Yahoo '
                    . 'exchange code has been confirmed.'
            ]);

            return;
        }

        $fetcher = $this->createDatabaseFetcher();
        $tickerRepository = new SecurityTickerRepository($fetcher);
        $priceRepository = new SecurityPriceRepository($fetcher);
        $client = new YahooFinanceClient();

        try {
            $result = $this->resolveAndGetPrice(
                $tickerRepository,
                $priceRepository,
                $client,
                $isin,
                $place,
                $expectedExchange,
                $requestedDate
            );
        } catch (DatabaseFetcherException $e) {
            http_response_code(500);
            echo json_encode(['message' => 'Database error']);

            return;
        }

        if (is_string($result)) {
            $this->respondWithError($result, $isin);

            return;
        }

        $responseBody = [
            'isin' => $isin,
            'place' => $place,
            'ticker' => $result['ticker'],
            'date' => $result['date'],
            'price' => $result['price'],
            'currency' => $result['currency']
        ];

        if ($result['placeMismatch']) {
            $responseBody['note'] = 'No Yahoo listing found on the requested place (' . $place . '); '
                . 'the price above comes from an alternative listing of the same ISIN instead.';
        }

        http_response_code(200);
        echo json_encode($responseBody);
    }

    private function respondWithError(string $error, string $isin): void
    {
        if ($error === YahooFinanceClient::ERROR_NOT_FOUND) {
            http_response_code(404);
            echo json_encode(['message' => 'Unknown ISIN or no price data found: ' . $isin]);

            return;
        }

        http_response_code(502);
        echo json_encode(['message' => 'Could not retrieve data from the upstream source']);
    }

    /**
     * @return array{ticker: string, date: string, price: float, currency: string, placeMismatch: bool}|string
     *         Array on success, or one of the YahooFinanceClient::ERROR_* constants on failure.
     */
    private function resolveAndGetPrice(
        SecurityTickerRepository $tickerRepository,
        SecurityPriceRepository $priceRepository,
        YahooFinanceClient $client,
        string $isin,
        string $place,
        string $expectedExchange,
        ?string $requestedDate
    ): array|string {
        $cachedTicker = $tickerRepository->findCachedTicker($isin, $place);

        if ($cachedTicker === null) {
            // First time this (isin, place) pair is seen: resolve the ticker via search, then
            // fetch the price once (unconditionally, skipping the price cache for this one call)
            // since the currency - needed to store alongside the ticker - only comes back from
            // the chart endpoint, not the search endpoint.
            return $this->resolveTickerAndFetchFirstPrice(
                $tickerRepository,
                $priceRepository,
                $client,
                $isin,
                $place,
                $expectedExchange,
                $requestedDate
            );
        }

        $ticker = $cachedTicker['ticker'];
        $currency = $cachedTicker['currency'];
        $today = gmdate('Y-m-d');

        if ($requestedDate !== null) {
            // A specific past date was requested: if already cached, never re-fetch, since a
            // historical closing price is immutable.
            $cachedPrice = $priceRepository->findCachedPrice($ticker, $requestedDate);

            if ($cachedPrice !== null) {
                return [
                    'ticker' => $ticker,
                    'date' => $requestedDate,
                    'price' => $cachedPrice,
                    'currency' => $currency,
                    'placeMismatch' => false
                ];
            }
        } else {
            // "Today"'s price: unlike a historical one it isn't immutable, so it's only served
            // from cache while still within the TTL. Past that, fall through and re-fetch.
            $cached = $priceRepository->findCachedPriceWithAge($ticker, $today);

            if ($cached !== null && $cached['ageSeconds'] < self::TODAY_PRICE_CACHE_TTL_SECONDS) {
                return [
                    'ticker' => $ticker,
                    'date' => $today,
                    'price' => $cached['price'],
                    'currency' => $currency,
                    'placeMismatch' => false
                ];
            }
        }

        $fetched = $client->getPriceOnOrBefore($ticker, $requestedDate);

        if (is_string($fetched)) {
            return $fetched;
        }

        // Cached either way now: forever for a past date (immutable), or for
        // TODAY_PRICE_CACHE_TTL_SECONDS for "today" (storePrice's ON DUPLICATE KEY UPDATE both
        // replaces the price and refreshes created_at, which is what the TTL is measured
        // against on the next request).
        $priceRepository->storePrice($ticker, $fetched['date'], $fetched['price']);

        return [
            'ticker' => $ticker,
            'date' => $fetched['date'],
            'price' => $fetched['price'],
            'currency' => $currency,
            'placeMismatch' => false
        ];
    }

    /**
     * @return array{ticker: string, date: string, price: float, currency: string, placeMismatch: bool}|string
     */
    private function resolveTickerAndFetchFirstPrice(
        SecurityTickerRepository $tickerRepository,
        SecurityPriceRepository $priceRepository,
        YahooFinanceClient $client,
        string $isin,
        string $place,
        string $expectedExchange,
        ?string $requestedDate
    ): array|string {
        $candidates = $client->searchIsin($isin);

        if (is_string($candidates)) {
            return $candidates;
        }

        if ($candidates === []) {
            return YahooFinanceClient::ERROR_NOT_FOUND;
        }

        $placeMismatch = true;
        $ticker = $candidates[0]['symbol'];

        foreach ($candidates as $candidate) {
            if ($candidate['exchange'] === $expectedExchange) {
                $ticker = $candidate['symbol'];
                $placeMismatch = false;

                break;
            }
        }

        $fetched = $client->getPriceOnOrBefore($ticker, $requestedDate);

        if (is_string($fetched)) {
            return $fetched;
        }

        $tickerRepository->storeTicker($isin, $place, $ticker, $fetched['currency']);
        $priceRepository->storePrice($ticker, $fetched['date'], $fetched['price']);

        return [
            'ticker' => $ticker,
            'date' => $fetched['date'],
            'price' => $fetched['price'],
            'currency' => $fetched['currency'],
            'placeMismatch' => $placeMismatch
        ];
    }

    private function createDatabaseFetcher(): DatabaseFetcher
    {
        $config = require __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'config.php';
        $dbConfig = $config['db'];

        return new DatabaseFetcher(new DatabaseConnection(
            $dbConfig['host'],
            $dbConfig['database'],
            $dbConfig['username'],
            $dbConfig['password'],
            DatabaseConnection::UTF8_MB4
        ));
    }

    private function isValidIsin(string $isin): bool
    {
        return (bool) preg_match('/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/', $isin);
    }

    /**
     * @return string|null|false The requested date, null if none was requested (use latest),
     *                            or false if the provided date is malformed.
     */
    private function getRequestedDate(array $parsedQuery): string|null|false
    {
        if (empty($parsedQuery['date'])) {
            return null;
        }

        $date = $parsedQuery['date'];

        if (! is_string($date) || ! $this->isValidDate($date)) {
            return false;
        }

        return $date;
    }

    private function isValidDate(string $date): bool
    {
        $dateTime = \DateTime::createFromFormat('Y-m-d', $date);

        return $dateTime !== false && $dateTime->format('Y-m-d') === $date;
    }

    /**
     * Serves a human-readable API documentation page (Swagger UI) backed by an inline OpenAPI
     * 3.0 spec, so the whole thing works from a single endpoint with no extra files.
     */
    private function renderOpenApiDoc(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Financial Instrument API',
                'description' => 'Resolves the closing price of a stock or ETF, identified by its ISIN and '
                    . 'trading place, for the latest trading day or any past date - caching per '
                    . '(ticker, date) so repeated historical lookups never re-query Yahoo Finance.'
                    . "\n\n"
                    . '### About `place`' . "\n\n"
                    . 'The same ISIN can be listed on several exchanges. `place` disambiguates which one '
                    . 'to use, matching the "Place boursière" / "Lieu d\'exécution" codes used by Degiro. '
                    . 'Currently known codes: ' . implode(', ', array_keys(self::EXCHANGE_BY_PLACE)) . '. '
                    . 'If no Yahoo listing is found on the requested place, the response falls back to '
                    . 'whatever listing Yahoo does find for that ISIN, and adds a `note` field to flag it.'
                    . "\n\n"
                    . '### About `currency`' . "\n\n"
                    . 'The price is always returned in the instrument\'s native trading currency (EUR, '
                    . 'USD, ...) - this API does not perform currency conversion. For that, call a '
                    . 'currency conversion service separately.',
                'version' => '1.0.0'
            ],
            'paths' => [
                '/' . self::PRICE_ENDPOINT . '/{isin}' => [
                    'get' => [
                        'summary' => 'Get the closing price of a stock/ETF for a given date',
                        'parameters' => [
                            [
                                'name' => 'isin',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                                'description' => 'The instrument\'s 12-character ISIN code, e.g. LU1681044480'
                            ],
                            [
                                'name' => 'place',
                                'in' => 'query',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                                'description' => 'The trading place code (e.g. EPA, NSY, NDQ) used to '
                                    . 'disambiguate which listing of this ISIN to use.'
                            ],
                            [
                                'name' => 'date',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'string', 'format' => 'date'],
                                'description' => 'Date to use for the price, in YYYY-MM-DD format. '
                                    . 'Defaults to the latest available trading day when omitted. If the '
                                    . 'given date isn\'t a trading day, the last trading day before it is '
                                    . 'used instead.'
                            ]
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Price found',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/PriceResult']
                                    ]
                                ]
                            ],
                            '400' => [
                                'description' => 'Invalid isin, place or date',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Error']
                                    ]
                                ]
                            ],
                            '404' => [
                                'description' => 'Unknown ISIN or no price data found',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Error']
                                    ]
                                ]
                            ],
                            '502' => [
                                'description' => 'Could not retrieve data from the upstream source',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Error']
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ],
            'components' => [
                'schemas' => [
                    'PriceResult' => [
                        'type' => 'object',
                        'properties' => [
                            'isin' => ['type' => 'string', 'example' => 'LU1681044480'],
                            'place' => ['type' => 'string', 'example' => 'EPA'],
                            'ticker' => [
                                'type' => 'string',
                                'example' => 'AASI.PA',
                                'description' => 'The resolved Yahoo Finance ticker that was actually used.'
                            ],
                            'date' => [
                                'type' => 'string',
                                'format' => 'date',
                                'example' => '2026-01-02',
                                'description' => 'The actual trading day the price applies to (may differ '
                                    . 'from the requested date if it fell on a weekend/holiday).'
                            ],
                            'price' => ['type' => 'number', 'example' => 45.12],
                            'currency' => [
                                'type' => 'string',
                                'example' => 'EUR',
                                'description' => 'The native trading currency of this listing.'
                            ],
                            'note' => [
                                'type' => 'string',
                                'description' => 'Present only when no listing was found on the '
                                    . 'requested place and an alternative listing was used instead.'
                            ]
                        ]
                    ],
                    'Error' => [
                        'type' => 'object',
                        'properties' => [
                            'message' => ['type' => 'string']
                        ]
                    ]
                ]
            ]
        ];

        $encodedSpec = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');

        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Financial Instrument API documentation</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.17.14/swagger-ui.min.css">
</head>
<body>
    <div id="swagger-ui"></div>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.17.14/swagger-ui-bundle.min.js"></script>
    <script>
        window.onload = function () {
            SwaggerUIBundle({
                spec: {$encodedSpec},
                dom_id: '#swagger-ui'
            });
        };
    </script>
</body>
</html>
HTML;
    }
}

<?php

namespace App;

class YahooFinanceClient
{
    private const SEARCH_URL = 'https://query1.finance.yahoo.com/v1/finance/search';
    private const CHART_URL = 'https://query1.finance.yahoo.com/v8/finance/chart';

    public const ERROR_NOT_FOUND = 'not_found';
    public const ERROR_UPSTREAM = 'upstream_error';

    // How many days to look back from the requested date when fetching a historical price.
    // Yahoo's chart endpoint already skips non-trading days on its own (confirmed by manual
    // testing), so requesting a short window ending at the requested date and keeping the last
    // point returned is enough to land on the correct last trading day, even across long
    // weekends or multi-day public holidays. 10 days comfortably covers those.
    private const HISTORY_LOOKBACK_DAYS = 10;

    /**
     * Searches Yahoo Finance for a given ISIN, and returns every quote candidate found, so the
     * caller can pick the one matching the expected exchange (see App::EXCHANGE_BY_PLACE).
     *
     * @return list<array{symbol: string, exchange: string}>|string List of candidates (possibly
     *         empty if the ISIN isn't recognized at all) on success, or one of the self::ERROR_*
     *         constants on failure.
     */
    public function searchIsin(string $isin): array|string
    {
        $url = self::SEARCH_URL . '?q=' . urlencode($isin) . '&quotesCount=10&newsCount=0';

        $response = $this->request($url);

        if (is_string($response)) {
            return $response;
        }

        $quotes = $response['quotes'] ?? null;

        if (! is_array($quotes)) {
            return self::ERROR_UPSTREAM;
        }

        $candidates = [];

        foreach ($quotes as $quote) {
            if (! isset($quote['symbol'], $quote['exchange']) || ! is_string($quote['symbol']) || ! is_string($quote['exchange'])) {
                continue;
            }

            $candidates[] = [
                'symbol' => $quote['symbol'],
                'exchange' => $quote['exchange']
            ];
        }

        return $candidates;
    }

    /**
     * Fetches the closing price of $ticker on the last trading day on or before $date (or the
     * latest trading day if $date is null), along with the currency the ticker is quoted in.
     *
     * Uses the `close` field (the actual price traded that day), not `adjclose` (retroactively
     * adjusted for dividends/splits), since the former is what a real trade on that day reflects.
     *
     * @return array{date: string, price: float, currency: string}|string Array on success, or
     *         one of the self::ERROR_* constants on failure.
     */
    public function getPriceOnOrBefore(string $ticker, ?string $date): array|string
    {
        $endDate = $date ?? gmdate('Y-m-d');

        $endDateTime = \DateTime::createFromFormat('Y-m-d', $endDate, new \DateTimeZone('UTC'));

        if ($endDateTime === false) {
            return self::ERROR_UPSTREAM;
        }

        $startDateTime = (clone $endDateTime)->modify('-' . self::HISTORY_LOOKBACK_DAYS . ' days');

        // period2 is exclusive-ish in practice for daily candles landing exactly on midnight, so
        // push it one day past $endDate to make sure a trading day matching $endDate itself is
        // included, not just days strictly before it.
        $period1 = $startDateTime->getTimestamp();
        $period2 = $endDateTime->modify('+1 day')->getTimestamp();

        $url = self::CHART_URL . '/' . rawurlencode($ticker)
            . '?period1=' . $period1
            . '&period2=' . $period2
            . '&interval=1d';

        $response = $this->request($url);

        if (is_string($response)) {
            return $response;
        }

        $result = $response['chart']['result'][0] ?? null;

        if (! is_array($result)) {
            return self::ERROR_NOT_FOUND;
        }

        $currency = $result['meta']['currency'] ?? null;
        $timestamps = $result['timestamp'] ?? null;
        $closes = $result['indicators']['quote'][0]['close'] ?? null;

        if (
            ! is_string($currency)
            || ! is_array($timestamps)
            || ! is_array($closes)
            || count($timestamps) === 0
            || count($timestamps) !== count($closes)
        ) {
            return self::ERROR_NOT_FOUND;
        }

        // Walk backwards to find the last point with a non-null close (a trading day can have a
        // null close if the session was halted), which by construction is the last trading day
        // on or before $endDate given how the window was built above.
        for ($i = count($timestamps) - 1; $i >= 0; $i--) {
            if ($closes[$i] === null || ! is_numeric($closes[$i])) {
                continue;
            }

            return [
                'date' => gmdate('Y-m-d', (int) $timestamps[$i]),
                'price' => (float) $closes[$i],
                'currency' => strtoupper($currency)
            ];
        }

        return self::ERROR_NOT_FOUND;
    }

    /**
     * @return array|string Decoded JSON body on success, or one of the self::ERROR_* constants on failure.
     */
    private function request(string $url): array|string
    {
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_TIMEOUT, 10);
        curl_setopt($curl, CURLOPT_HTTPHEADER, ['Accept: application/json']);

        // Yahoo (like CoinGecko) sits behind bot protection that can reject requests with an
        // empty/missing User-Agent. PHP's cURL doesn't send one by default, so this needs to be
        // explicit.
        curl_setopt($curl, CURLOPT_USERAGENT, 'financial-instrument-api/1.0 (+https://github.com/)');

        $result = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($result === false) {
            return self::ERROR_UPSTREAM;
        }

        if ($httpCode === 404) {
            return self::ERROR_NOT_FOUND;
        }

        if ($httpCode !== 200) {
            return self::ERROR_UPSTREAM;
        }

        $decoded = json_decode($result, true);

        if (! is_array($decoded)) {
            return self::ERROR_UPSTREAM;
        }

        return $decoded;
    }
}

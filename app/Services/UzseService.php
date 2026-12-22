<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\DomCrawler\Crawler;

class UzseService
{
    private const BASE_URL = 'https://www.uzse.uz';

    /**
     * uzse.uz rejects a bare "Mozilla/5.0" user agent (403 / 502), so send a full browser one.
     */
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    public function getSecurities(): array
    {
        try {
            $response = Http::withHeaders($this->jsonHeaders())
                ->timeout(30)
                ->retry(2, 1000, throw: false)
                ->get(self::BASE_URL.'/isu_infos/names', ['mkt_id' => 'STK']);
        } catch (\Throwable $e) {
            Log::error('Failed to fetch UZSE securities list', ['error' => $e->getMessage()]);

            return [];
        }

        if ($response->failed()) {
            Log::error('Failed to fetch UZSE securities list', ['status' => $response->status()]);

            return [];
        }

        $securities = [];

        $rows = $response->json();

        if (! is_array($rows)) {
            Log::error('UZSE securities list is not JSON', ['body' => mb_substr($response->body(), 0, 200)]);

            return [];
        }

        foreach ($rows as $row) {
            if (! is_array($row) || count($row) < 3) {
                continue;
            }

            [$isin, $symbol, $companyName] = $row;
            $securities[$symbol] = [
                'isin' => $isin,
                'symbol' => $symbol,
                'company_name' => $this->extractCompanyName($companyName),
            ];
        }

        return $securities;
    }

    public function getStockHistory(string $isin): array
    {
        $crawler = $this->fetchStockHistoryPage($isin);

        if ($crawler === null) {
            return [];
        }

        $latest = $this->parseLatestTrade($crawler);

        if ($latest !== []) {
            return $this->stripHistoryTimestamp($latest);
        }

        $daily = $this->parseDailyHistoryLatestRow($crawler);

        if ($daily === []) {
            return [];
        }

        return $this->stripHistoryTimestamp($daily);
    }

    /**
     * @return list<array{date: string, price: float, change: float, quantity: int, volume: float}>
     */
    public function getStockHistoryDays(string $isin): array
    {
        $crawler = $this->fetchStockHistoryPage($isin);

        if ($crawler === null) {
            return [];
        }

        $rows = $this->parseAllStockHistoryRows($crawler);
        $latest = $this->parseLatestTrade($crawler);

        if ($latest !== []) {
            $latestDate = $this->normalizeTradeDateKey($latest['date']);
            $hasLatestDate = false;

            foreach ($rows as $row) {
                if ($this->normalizeTradeDateKey($row['date']) === $latestDate) {
                    $hasLatestDate = true;

                    break;
                }
            }

            if (! $hasLatestDate) {
                array_unshift($rows, $latest);
                usort($rows, fn (array $a, array $b) => $b['timestamp'] <=> $a['timestamp']);
            }
        }

        return array_map(
            fn (array $row) => $this->stripHistoryTimestamp($row),
            $rows,
        );
    }

    private function fetchStockHistoryPage(string $isin): ?Crawler
    {
        try {
            $response = Http::withHeaders($this->historyHeaders())
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->timeout(20)
                ->connectTimeout(5)
                ->retry(2, 1000, throw: false)
                ->get(self::BASE_URL.'/isu_infos/STK', [
                    'isu_cd' => $isin,
                    '_' => (string) microtime(true),
                ]);

            if ($response->failed()) {
                Log::error('Failed to fetch UZSE stock history', [
                    'isin' => $isin,
                    'status' => $response->status(),
                ]);

                return null;
            }

            return new Crawler($response->body());
        } catch (\Throwable $e) {
            Log::error('Failed to fetch UZSE stock history', [
                'isin' => $isin,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Latest trade from today's session (summary block or intraday table).
     *
     * @return array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}|array{}
     */
    private function parseLatestTrade(Crawler $crawler): array
    {
        $summary = $this->parseLatestTradeSummary($crawler);

        if ($summary !== []) {
            return $summary;
        }

        return $this->parseIntradayLatestRow($crawler);
    }

    /**
     * Older page layout: a summary block with the last price. Kept in case it comes back.
     *
     * @return array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}|array{}
     */
    private function parseLatestTradeSummary(Crawler $crawler): array
    {
        $date = null;

        $crawler->filter('div.text-left')->each(function (Crawler $node) use (&$date) {
            $text = trim(preg_replace('/\s+/u', ' ', $node->text()));

            if (preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', $text)) {
                $date = $text;
            }
        });

        $priceNodes = $crawler->filter('span.trd-price');

        if ($date === null || $priceNodes->count() === 0) {
            return [];
        }

        $price = $this->parsePrice($priceNodes->first()->text());
        $timestamp = $this->parseTradeDate($date);

        if ($price <= 0 || $timestamp === null) {
            return [];
        }

        return [
            'date' => $date,
            'price' => $price,
            'change' => 0.0,
            'quantity' => 0,
            'volume' => 0.0,
            'timestamp' => $timestamp,
        ];
    }

    /**
     * The "Время" table lists every trade of the last trading day, newest first
     * ("22 дек., 16:02 | 108.5 | ▲ 1.5 | 500 | 54,250"). The change column is
     * against the previous day's close.
     *
     * Returns the latest trade's price and change, with quantity and volume
     * summed over the whole day, so they match the daily history row.
     *
     * @return array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}|array{}
     */
    private function parseIntradayLatestRow(Crawler $crawler): array
    {
        $table = $this->findTable($crawler, 'Время');

        if ($table === null) {
            return [];
        }

        $trades = $this->parseTableRows($table);

        if ($trades === []) {
            return [];
        }

        $latest = $trades[0];
        $day = date('Y-m-d', $latest['timestamp']);

        $sameDay = array_filter($trades, fn (array $t) => date('Y-m-d', $t['timestamp']) === $day);
        $latest['quantity'] = array_sum(array_column($sameDay, 'quantity'));
        $latest['volume'] = round(array_sum(array_column($sameDay, 'volume')), 2);

        return $latest;
    }

    /**
     * @return array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}|array{}
     */
    private function parseDailyHistoryLatestRow(Crawler $crawler): array
    {
        return $this->parseAllStockHistoryRows($crawler)[0] ?? [];
    }

    /**
     * The daily history table ("Дата | Цена закрытия | Изменение | ..."), newest first.
     *
     * @return list<array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}>
     */
    private function parseAllStockHistoryRows(Crawler $crawler): array
    {
        $table = $this->findTable($crawler, 'Цена закрытия');

        return $table === null ? [] : $this->parseTableRows($table);
    }

    /**
     * Find a table by a word in its header row. The page layout changes from time
     * to time, so tables are never picked by their position on the page.
     */
    private function findTable(Crawler $crawler, string $header): ?Crawler
    {
        $found = null;

        $crawler->filter('table')->each(function (Crawler $table) use ($header, &$found) {
            if ($found !== null) {
                return;
            }

            $headers = implode(' ', $table->filter('th')->each(fn (Crawler $th) => $th->text()));

            if (str_contains($headers, $header)) {
                $found = $table;
            }
        });

        return $found;
    }

    /**
     * @return list<array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}>
     */
    private function parseTableRows(Crawler $table): array
    {
        $rows = [];

        $table->filter('tr')->each(function (Crawler $row) use (&$rows) {
            $parsed = $this->parseHistoryTableRow($row);

            if ($parsed !== []) {
                $rows[] = $parsed;
            }
        });

        // Stable sort: rows with the same timestamp keep the page's (newest first) order.
        usort($rows, fn (array $a, array $b) => $b['timestamp'] <=> $a['timestamp']);

        return $rows;
    }

    /**
     * @return array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}|array{}
     */
    private function parseHistoryTableRow(Crawler $row): array
    {
        $cells = $row->filter('td');

        if ($cells->count() < 5) {
            return [];
        }

        $dateText = trim(preg_replace('/\s+/u', ' ', $cells->eq(0)->text()));
        $price = $this->parsePrice($cells->eq(1)->text());
        $timestamp = $this->parseTradeDate($dateText);

        if ($price <= 0 || $timestamp === null) {
            return [];
        }

        // Intraday rows say "22 дек., 16:02"; the rest of the app expects "22.12.2026, 16:02".
        if (! preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}/', $dateText)) {
            $dateText = date('d.m.Y, H:i', $timestamp);
        }

        return [
            'date' => $dateText,
            'price' => $price,
            'change' => $this->parseChange($cells->eq(2)),
            'quantity' => $this->parseQuantity($cells->eq(3)->text()),
            'volume' => $this->parseVolume($cells->eq(4)->text()),
            'timestamp' => $timestamp,
        ];
    }

    private function normalizeTradeDateKey(string $date): string
    {
        $timestamp = $this->parseTradeDate($date);

        if ($timestamp === null) {
            return trim($date);
        }

        return date('Y-m-d', $timestamp);
    }

    /**
     * @param  array{date: string, price: float, change: float, quantity: int, volume: float, timestamp: int}  $row
     * @return array{date: string, price: float, change: float, quantity: int, volume: float}
     */
    private function stripHistoryTimestamp(array $row): array
    {
        unset($row['timestamp']);

        return $row;
    }

    /**
     * Latest value of the UPI price index. The old /indices endpoint is gone (404);
     * the site's index page now loads its daily values from /api/upi/upi/history.
     */
    public function getIndex(): float
    {
        try {
            $response = Http::withHeaders($this->jsonHeaders())
                ->timeout(20)
                ->connectTimeout(5)
                ->retry(2, 1000, throw: false)
                ->get(self::BASE_URL.'/api/upi/upi/history');
        } catch (\Throwable $e) {
            Log::error('Failed to fetch UZSE index', ['error' => $e->getMessage()]);

            return 0.0;
        }

        if ($response->failed()) {
            Log::error('Failed to fetch UZSE index', ['status' => $response->status()]);

            return 0.0;
        }

        $points = array_filter(
            is_array($response->json()) ? $response->json() : [],
            fn ($p) => is_array($p) && isset($p['tradeDate']) && is_numeric($p['value'] ?? null),
        );

        if ($points === []) {
            Log::error('UZSE index response has no values');

            return 0.0;
        }

        usort($points, fn (array $a, array $b) => strcmp((string) $a['tradeDate'], (string) $b['tradeDate']));

        return round((float) end($points)['value'], 2);
    }

    /**
     * UZSE history table prices are already in full soums (e.g. "6,398" → 6398).
     */
    private function parsePrice(string $text): float
    {
        return floatval(str_replace(',', '', trim($text)));
    }

    private function parseTradeDate(string $text): ?int
    {
        $text = preg_replace('/\s+/u', ' ', trim($text));

        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[,\s]+(\d{1,2}):(\d{2}))?/u', $text, $matches)) {
            return $this->buildTimestamp(
                (int) $matches[3],
                (int) $matches[2],
                (int) $matches[1],
                isset($matches[4]) ? (int) $matches[4] : 0,
                isset($matches[5]) ? (int) $matches[5] : 0,
            );
        }

        // "22 декабря 2026, 16:02", "22 дек. 2026, 16:02", "22 дек., 16:02", "22 декабря 2026"
        if (preg_match('/^(\d{1,2})\s+([а-яё]+)\.?(?:\s+(\d{4}))?(?:,?\s*(\d{1,2}):(\d{2}))?$/iu', $text, $matches)) {
            $month = $this->russianMonthToNumber($matches[2]);

            if ($month === null) {
                return null;
            }

            $day = (int) $matches[1];
            $hour = isset($matches[4]) && $matches[4] !== '' ? (int) $matches[4] : 0;
            $minute = isset($matches[5]) && $matches[5] !== '' ? (int) $matches[5] : 0;

            if (isset($matches[3]) && $matches[3] !== '') {
                return $this->buildTimestamp((int) $matches[3], $month, $day, $hour, $minute);
            }

            // No year: it is this year, unless that would be in the future
            // (e.g. "30 дек." read on 2 January belongs to last year).
            $year = (int) date('Y');
            $timestamp = $this->buildTimestamp($year, $month, $day, $hour, $minute);

            if ($timestamp !== null && $timestamp > time() + 86400) {
                $timestamp = $this->buildTimestamp($year - 1, $month, $day, $hour, $minute);
            }

            return $timestamp;
        }

        return null;
    }

    private function buildTimestamp(
        int $year,
        int $month,
        int $day,
        int $hour = 0,
        int $minute = 0,
    ): ?int {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return mktime($hour, $minute, 0, $month, $day, $year) ?: null;
    }

    private function russianMonthToNumber(string $month): ?int
    {
        $month = mb_strtolower(trim($month, " \t."));

        // The site uses both full ("декабря") and short ("дек.", "сент.") month names.
        $prefixes = [
            'янв' => 1,
            'фев' => 2,
            'мар' => 3,
            'апр' => 4,
            'май' => 5,
            'мая' => 5,
            'июн' => 6,
            'июл' => 7,
            'авг' => 8,
            'сен' => 9,
            'окт' => 10,
            'ноя' => 11,
            'дек' => 12,
        ];

        foreach ($prefixes as $prefix => $number) {
            if (str_starts_with($month, $prefix)) {
                return $number;
            }
        }

        return null;
    }

    private function parseChange(Crawler $cell): float
    {
        $text = trim($cell->text());
        $value = floatval(str_replace([',', '▲', '▼', ' '], '', $text));
        $class = $cell->attr('class') ?? '';

        if ($class === '' && $cell->filter('span')->count() > 0) {
            $class = $cell->filter('span')->first()->attr('class') ?? '';
        }

        if (str_contains($class, 'price-down') || str_contains($text, '▼')) {
            return -abs($value);
        }

        if (str_contains($class, 'price-up') || str_contains($text, '▲')) {
            return abs($value);
        }

        return $value;
    }

    private function extractCompanyName(string $text): string
    {
        return trim(str_replace(['<', '>'], '', html_entity_decode($text)));
    }

    private function parseQuantity(string $text): int
    {
        return intval(str_replace(',', '', trim($text)));
    }

    private function parseVolume(string $text): float
    {
        return floatval(str_replace(',', '', trim($text)));
    }

    private function htmlHeaders(): array
    {
        return [
            'Accept' => 'text/html,application/xhtml+xml',
            'Accept-Language' => 'ru,uz;q=0.9,en;q=0.8',
            'User-Agent' => self::USER_AGENT,
        ];
    }

    private function historyHeaders(): array
    {
        return array_merge($this->htmlHeaders(), [
            'Cache-Control' => 'no-cache',
            'Pragma' => 'no-cache',
        ]);
    }

    private function jsonHeaders(): array
    {
        return [
            'Accept' => 'application/json',
            'Accept-Language' => 'ru,uz;q=0.9,en;q=0.8',
            'User-Agent' => self::USER_AGENT,
        ];
    }
}

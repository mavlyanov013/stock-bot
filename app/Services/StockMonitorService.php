<?php

namespace App\Services;

use App\Models\Stock;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StockMonitorService
{
    private const INDEX_CACHE_KEY = 'uzse:last_index';

    private const WEEK_START_CACHE_KEY = 'week_start_date';

    private const TIMEZONE = 'Asia/Tashkent';

    public function __construct(
        private UzseService $uzse,
        private TelegramService $telegram,
    ) {}

    public function check(?Command $command = null): void
    {
        $minChange = (float) config('services.uzse.min_change', 0);
        $stocks = Stock::whereNotNull('isin')->get();

        if ($stocks->isEmpty()) {
            Log::warning('No stocks with ISIN found. Run stocks:sync first.');
            $command?->warn('No stocks with ISIN found. Run stocks:sync first.');

            return;
        }

        $command?->info("Loaded {$stocks->count()} stocks to check.");

        $this->ensureWeekTracking();

        $processed = 0;
        $savedCount = 0;
        $alertCount = 0;

        foreach ($stocks as $stock) {
            $processed++;
            $command?->info("Processing: {$stock->symbol}");

            try {
                $history = $this->uzse->getStockHistory($stock->isin);
            } catch (\Throwable $e) {
                Log::error('Stock check failed', [
                    'symbol' => $stock->symbol,
                    'isin' => $stock->isin,
                    'error' => $e->getMessage(),
                ]);
                $command?->error("Failed {$stock->symbol}: {$e->getMessage()}");

                sleep(2);

                continue;
            }

            if (empty($history) || $history['price'] <= 0) {
                Log::info('No history', ['symbol' => $stock->symbol]);
                sleep(2);

                continue;
            }

            if (! empty($history) && $history['price'] > 0) {
                try {
                    $affected = DB::table('stocks')
                        ->where('id', $stock->id)
                        ->update([
                            'last_price' => $history['price'],
                            'last_checked_at' => now(),
                        ]);
                    Log::info('DB updated', [
                        'symbol' => $stock->symbol,
                        'price' => $history['price'],
                        'affected' => $affected,
                    ]);

                    if ($affected > 0) {
                        $savedCount++;
                    }
                } catch (\Exception $e) {
                    Log::error('DB error', ['symbol' => $stock->symbol, 'error' => $e->getMessage()]);
                }
            }

            Log::info('Got history', ['symbol' => $stock->symbol, 'price' => $history['price']]);

            $previousPrice = $stock->last_price;
            $newPrice = $history['price'];

            $this->updateWeekOpenPrice($stock, $newPrice, $history);

            // Any real change counts; UZSE_MIN_CHANGE can raise the bar (in so'm).
            $priceChanged = $previousPrice !== null
                && abs($newPrice - $previousPrice) > 0.000001
                && abs($newPrice - $previousPrice) >= $minChange;

            if ($priceChanged) {
                $stock->prev_price = $previousPrice;
            }

            $stock->last_price = $history['price'];
            $stock->last_checked_at = now();
            $saved = $stock->save();

            Log::info('Save result', [
                'symbol' => $stock->symbol,
                'saved' => $saved,
                'price' => $stock->last_price,
            ]);

            Log::info('Alert debug', [
                'symbol' => $stock->symbol,
                'previous_price' => $previousPrice,
                'new_price' => $newPrice,
                'price_changed' => $priceChanged,
                'quantity' => $history['quantity'],
            ]);

            if ($this->shouldSendPriceAlert($history, $priceChanged)) {
                $change = $newPrice - $previousPrice;
                $pct = $previousPrice != 0 ? ($change / $previousPrice) * 100 : 0;

                try {
                    $this->telegram->sendMessage($this->formatPriceAlert(
                        $stock,
                        $newPrice,
                        $previousPrice,
                        $change,
                        $pct,
                        $history['quantity'],
                        $history['date'] ?? null,
                    ));
                    $alertCount++;
                } catch (\Throwable $e) {
                    Log::error('Telegram alert failed', [
                        'symbol' => $stock->symbol,
                        'error' => $e->getMessage(),
                    ]);
                    $command?->error("Telegram alert failed for {$stock->symbol}: {$e->getMessage()}");
                }
            }

            sleep(2);
        }

        Log::info('Check complete', [
            'total' => $processed,
            'saved' => $savedCount,
            'alerted' => $alertCount,
        ]);

        $this->checkIndex();
    }

    public function sendTodaySummary(?Command $command = null, ?string $date = null): bool
    {
        $targetDate = $this->resolveSummaryDate($date);

        Log::info('Today summary starting', [
            'input_date' => $date,
            'target_date' => $targetDate,
        ]);

        $results = $this->collectDayTradeResults($targetDate, $command);

        if ($results === null) {
            return false;
        }

        $results = array_values(array_filter(
            $results,
            fn (array $row) => abs($row['change']) >= 0.00001,
        ));

        Log::info('Today summary matched stocks', [
            'count' => count($results),
            'target_date' => $targetDate,
            'symbols' => array_column($results, 'symbol'),
            'filter' => 'quantity > 0 and change != 0',
        ]);

        if ($results === []) {
            $command?->warn("No stocks with trades for {$targetDate}.");
            Log::warning('Today summary skipped: no stocks for date', ['date' => $targetDate]);

            return false;
        }

        usort($results, fn (array $a, array $b) => $b['change'] <=> $a['change']);

        $messages = $this->buildTodaySummaryMessages($results, $targetDate);

        Log::info('Today summary messages ready', [
            'parts' => count($messages),
            'lengths' => array_map(strlen(...), $messages),
        ]);

        foreach ($messages as $index => $message) {
            $command?->info('--- Telegram message part '.($index + 1).' ---');
            $command?->line($message);

            Log::info('Calling Telegram sendMessage for today summary', [
                'part' => $index + 1,
                'length' => strlen($message),
            ]);

            $this->telegram->sendMessage($message);
        }

        Log::info('Telegram sendMessage completed for today summary', [
            'parts' => count($messages),
        ]);

        return true;
    }

    public function sendDailySummary(?Command $command = null, ?string $date = null): bool
    {
        $targetDate = $this->resolveSummaryDate($date);

        Log::info('Daily summary starting', [
            'input_date' => $date,
            'target_date' => $targetDate,
        ]);

        $results = $this->collectDayTradeResults($targetDate, $command);

        if ($results === null) {
            return false;
        }

        Log::info('Daily summary matched stocks', [
            'count' => count($results),
            'target_date' => $targetDate,
            'symbols' => array_column($results, 'symbol'),
        ]);

        if ($results === []) {
            $command?->warn("No stocks with trades for {$targetDate}.");
            Log::warning('Daily summary skipped: no stocks for date', ['date' => $targetDate]);

            return false;
        }

        $messages = $this->buildDailySummaryMessages($results, $targetDate);

        Log::info('Daily summary messages ready', [
            'parts' => count($messages),
            'lengths' => array_map(strlen(...), $messages),
        ]);

        foreach ($messages as $index => $message) {
            $command?->info('--- Telegram message part '.($index + 1).' ---');
            $command?->line($message);

            Log::info('Calling Telegram sendMessage for daily summary', [
                'part' => $index + 1,
                'length' => strlen($message),
            ]);

            $this->telegram->sendMessage($message);
        }

        Log::info('Telegram sendMessage completed for daily summary', [
            'parts' => count($messages),
        ]);

        return true;
    }

    /**
     * @return list<array{symbol: string, price: float, change: float, quantity: int, volume: float, pct: float}>|null
     */
    private function collectDayTradeResults(string $targetDate, ?Command $command = null): ?array
    {
        $stocks = Stock::whereNotNull('isin')->get();
        $results = [];

        if ($stocks->isEmpty()) {
            $command?->warn('No stocks found.');
            Log::warning('Day trade summary skipped: no stocks');

            return null;
        }

        $command?->info("Loaded {$stocks->count()} stocks to summarize.");

        foreach ($stocks as $stock) {
            try {
                $history = $this->uzse->getStockHistory($stock->isin);
            } catch (\Throwable $e) {
                Log::warning('Day trade summary: failed to fetch stock', [
                    'symbol' => $stock->symbol,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (empty($history) || $history['price'] <= 0) {
                continue;
            }

            $historyDate = $this->normalizeHistoryDate($history['date'] ?? '');

            if ($historyDate !== $targetDate) {
                continue;
            }

            if ($history['quantity'] <= 0) {
                continue;
            }

            $previousPrice = $history['price'] - $history['change'];
            $pct = $previousPrice > 0 ? ($history['change'] / $previousPrice) * 100 : 0.0;

            $results[] = [
                'symbol' => $stock->symbol,
                'price' => $history['price'],
                'change' => $history['change'],
                'quantity' => $history['quantity'],
                'volume' => $history['volume'],
                'pct' => $pct,
            ];

            sleep(2);
        }

        return $results;
    }

    private function resolveSummaryDate(?string $date): string
    {
        if ($date === null || $date === '') {
            return now()->setTimezone(self::TIMEZONE)->format('d.m.Y');
        }

        return Carbon::parse($date, self::TIMEZONE)->format('d.m.Y');
    }

    private function normalizeHistoryDate(string $date): ?string
    {
        $date = trim(explode(',', $date)[0]);

        if ($date === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $date, $matches)) {
            return sprintf('%02d.%02d.%04d', (int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $matches)) {
            return Carbon::createFromDate((int) $matches[1], (int) $matches[2], (int) $matches[3])
                ->format('d.m.Y');
        }

        return null;
    }

    private function isHistoryDate(string $date, string $targetDate): bool
    {
        return $this->normalizeHistoryDate($date) === $targetDate;
    }

    private function buildTodaySummaryMessages(array $results, string $targetDate): array
    {
        $header = "<b>📊 Bugungi Natijalar — {$targetDate}</b>";
        $maxLength = 4000;
        $lines = array_map(
            fn (array $row) => $this->formatTodaySummaryLine($row['symbol'], $row['price'], $row['change']),
            $results,
        );

        $messages = [];
        $chunkLines = [];
        $chunkLength = 0;
        $isFirstChunk = true;

        foreach ($lines as $line) {
            $prefix = $isFirstChunk ? $header."\n\n" : '';
            $separator = $chunkLines === [] ? '' : "\n";
            $addedLength = strlen($separator) + strlen($line);

            if ($chunkLines === [] && $isFirstChunk) {
                $chunkLength = strlen($prefix) + strlen($line);
                $chunkLines = [$prefix.$line];
                continue;
            }

            if ($chunkLength + $addedLength > $maxLength) {
                $messages[] = implode("\n", $chunkLines);
                $chunkLines = [$line];
                $chunkLength = strlen($line);
                $isFirstChunk = false;
            } else {
                $chunkLines[] = $line;
                $chunkLength += $addedLength;
            }
        }

        if ($chunkLines !== []) {
            $messages[] = implode("\n", $chunkLines);
        }

        return $messages;
    }

    private function buildDailySummaryMessages(array $results, string $targetDate): array
    {
        $separator = '━━━━━━━━━━━━━━━━━━━━━';
        $traded = array_values(array_filter(
            $results,
            fn (array $row) => abs($row['change']) >= 0.00001,
        ));
        $gainers = array_values(array_filter($traded, fn (array $row) => $row['change'] > 0));
        $losers = array_values(array_filter($traded, fn (array $row) => $row['change'] < 0));

        usort($gainers, fn (array $a, array $b) => $b['pct'] <=> $a['pct']);
        usort($losers, fn (array $a, array $b) => $a['pct'] <=> $b['pct']);

        $totalVolume = array_sum(array_column($results, 'volume'));
        $totalDeals = array_sum(array_column($results, 'quantity'));

        $header = implode("\n", [
            "📊 <b>Kunlik Natijalar — {$targetDate}</b>",
            '🕐 Bozor yopildi: 16:00 (Toshkent)',
            '',
            '🏆 <b>Ko\'tarilganlar:</b>',
        ]);

        $bodyLines = $gainers === []
            ? ['—']
            : array_map(fn (array $row) => $this->formatDailySummaryLine($row, '🟢'), $gainers);

        $bodyLines[] = '';
        $bodyLines[] = '📉 <b>Tushganlar:</b>';

        if ($losers === []) {
            $bodyLines[] = '—';
        } else {
            array_push($bodyLines, ...array_map(
                fn (array $row) => $this->formatDailySummaryLine($row, '🔴'),
                $losers,
            ));
        }

        $footer = implode("\n", [
            '',
            $separator,
            '💹 <b>Kunlik savdo:</b>',
            '💰 Jami aylanma: '.$this->formatPrice($totalVolume)." so'm",
            '📦 Jami bitimlar: '.$this->formatQuantity($totalDeals).' ta',
            '📈 Ko\'tarildi: '.count($gainers).' ta',
            '📉 Tushdi: '.count($losers).' ta',
        ]);

        return $this->chunkSummaryMessages($header, $bodyLines, $footer);
    }

    /**
     * @param  list<string>  $bodyLines
     * @return list<string>
     */
    private function chunkSummaryMessages(string $header, array $bodyLines, string $footer, int $maxLength = 4000): array
    {
        $messages = [];
        $chunkLines = [];
        $chunkLength = 0;
        $isFirstChunk = true;
        $footerLength = strlen($footer);

        foreach ($bodyLines as $line) {
            $prefix = $isFirstChunk ? $header."\n" : '';
            $separator = $chunkLines === [] ? '' : "\n";
            $addedLength = strlen($separator) + strlen($line);
            $reserved = ($chunkLines === [] && $isFirstChunk) ? $footerLength : 0;

            if ($chunkLines === [] && $isFirstChunk) {
                $chunkLength = strlen($prefix) + strlen($line);
                $chunkLines = [$prefix.$line];
                continue;
            }

            if ($chunkLength + $addedLength + $reserved > $maxLength) {
                $messages[] = implode("\n", $chunkLines);
                $chunkLines = [$line];
                $chunkLength = strlen($line);
                $isFirstChunk = false;
            } else {
                $chunkLines[] = $line;
                $chunkLength += $addedLength;
            }
        }

        if ($chunkLines !== []) {
            $messages[] = implode("\n", $chunkLines).$footer;
        } elseif ($messages !== []) {
            $messages[array_key_last($messages)] .= $footer;
        } else {
            $messages[] = $header."\n".$footer;
        }

        return $messages;
    }

    private function formatDailySummaryLine(array $row, string $emoji): string
    {
        $isUp = $row['change'] >= 0;
        $arrow = $isUp ? '▲' : '▼';

        return sprintf(
            '%s %-5s — %s (%s %s / %s)',
            $emoji,
            $row['symbol'],
            $this->formatMoney($row['price']),
            $arrow,
            $this->formatSignedMoney($row['change']),
            $this->formatSignedWeeklyPct($row['pct']),
        );
    }

    private function formatTodaySummaryLine(string $symbol, float $price, float $change): string
    {
        $isUp = $change >= 0;
        $emoji = $isUp ? '🟢' : '🔴';
        $arrow = $isUp ? '▲' : '▼';

        return sprintf(
            '%s %-5s — %s (%s %s)',
            $emoji,
            $symbol,
            $this->formatMoney($price),
            $arrow,
            $this->formatSignedMoney($change),
        );
    }

    public function sendWeeklySummary(?Command $command = null): void
    {
        $stocks = Stock::whereNotNull('isin')->get();
        $tz = self::TIMEZONE;
        $weekMonday = now()->setTimezone($tz)->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekFriday = $weekMonday->copy()->addDays(4)->startOfDay();
        $summaryEnd = now()->setTimezone($tz)->startOfDay();

        if ($summaryEnd->gt($weekFriday)) {
            $summaryEnd = $weekFriday;
        }

        if ($stocks->isEmpty()) {
            $command?->warn('No stocks found.');
            Log::warning('Weekly summary skipped: no stocks');

            return;
        }

        $results = [];
        $totalVolume = 0.0;
        $totalDeals = 0;

        Log::info('Weekly summary starting', [
            'stock_count' => $stocks->count(),
            'week_start' => $weekMonday->format('d.m.Y'),
            'week_end' => $summaryEnd->format('d.m.Y'),
        ]);

        foreach ($stocks as $stock) {
            try {
                $historyDays = $this->uzse->getStockHistoryDays($stock->isin);
            } catch (\Throwable $e) {
                Log::warning('Weekly summary: failed to fetch stock', [
                    'symbol' => $stock->symbol,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            foreach ($historyDays as $day) {
                $historyDate = $this->normalizeHistoryDate($day['date'] ?? '');

                if ($historyDate === null || ! $this->isDateWithinWeek($historyDate, $weekMonday, $summaryEnd)) {
                    continue;
                }

                $totalVolume += $day['volume'];
                $totalDeals += $day['quantity'];
            }

            if ($stock->week_open_price === null || $stock->week_open_price <= 0) {
                sleep(2);

                continue;
            }

            $latestQuote = $historyDays[0] ?? [];

            if ($latestQuote === [] || $latestQuote['quantity'] <= 0) {
                sleep(2);

                continue;
            }

            $currentPrice = $latestQuote['price'];
            $weekOpen = $stock->week_open_price;
            $pct = (($currentPrice - $weekOpen) / $weekOpen) * 100;

            $results[] = [
                'symbol' => $stock->symbol,
                'pct' => $pct,
                'week_open' => $weekOpen,
                'current' => $currentPrice,
            ];

            sleep(2);
        }

        if ($results === []) {
            $command?->warn('No stocks with weekly data to summarize.');
            Log::warning('Weekly summary skipped: no qualifying stocks');

            return;
        }

        usort($results, fn (array $a, array $b) => $b['pct'] <=> $a['pct']);

        $message = $this->formatWeeklySummary(
            $results,
            $weekMonday->format('d.m.Y'),
            $summaryEnd->format('d.m.Y'),
            $totalVolume,
            $totalDeals,
        );

        $command?->info('--- Telegram message ---');
        $command?->line($message);
        $command?->info('--- end message ---');

        Log::info('Weekly summary message ready', [
            'length' => strlen($message),
            'total_volume' => $totalVolume,
            'total_deals' => $totalDeals,
            'stock_count' => count($results),
        ]);

        $this->telegram->sendMessage($message);
    }

    private function ensureWeekTracking(): void
    {
        $weekStart = now()
            ->setTimezone(self::TIMEZONE)
            ->startOfWeek(Carbon::MONDAY)
            ->format('Y-m-d');

        if (Cache::get(self::WEEK_START_CACHE_KEY) !== $weekStart) {
            Cache::forever(self::WEEK_START_CACHE_KEY, $weekStart);
            Stock::query()->update(['week_open_price' => null]);
        }
    }

    private function updateWeekOpenPrice(Stock $stock, float $price, array $quote): void
    {
        if ($quote === [] || $price <= 0) {
            return;
        }

        if ($stock->week_open_price === null) {
            Log::info('Attempting save', [
                'symbol' => $stock->symbol,
                'price' => $price,
                'field' => 'week_open_price',
            ]);

            $result = $stock->update(['week_open_price' => $price]);
            $stock->refresh();

            Log::info('Saved', [
                'symbol' => $stock->symbol,
                'price' => $stock->week_open_price,
                'result' => $result,
            ]);
        }
    }

    private function formatWeeklySummary(
        array $results,
        string $startDate,
        string $endDate,
        float $totalVolume,
        int $totalDeals,
    ): string {
        $gainers = array_values(array_filter($results, fn (array $r) => $r['pct'] > 0.005));
        $losers = array_values(array_filter($results, fn (array $r) => $r['pct'] < -0.005));
        $unchangedCount = count(array_filter($results, fn (array $r) => abs($r['pct']) <= 0.005));

        usort($gainers, fn (array $a, array $b) => $b['pct'] <=> $a['pct']);
        usort($losers, fn (array $a, array $b) => $a['pct'] <=> $b['pct']);

        $topGainers = array_slice($gainers, 0, 5);
        $topLosers = array_slice($losers, 0, 5);
        $separator = '━━━━━━━━━━━━━━━━━━━━━';

        $lines = [
            '📊 <b>Haftalik Natijalar</b>',
            "📅 {$startDate} — {$endDate}",
            '',
            $separator,
            '🏆 <b>Eng ko\'p o\'sganlar:</b>',
        ];

        if ($topGainers === []) {
            $lines[] = '—';
        } else {
            foreach ($topGainers as $row) {
                $lines[] = $this->formatWeeklySummaryLine($row, '🟢');
            }
        }

        $lines[] = '';
        $lines[] = '📉 <b>Eng ko\'p tushganlar:</b>';

        if ($topLosers === []) {
            $lines[] = '—';
        } else {
            foreach ($topLosers as $row) {
                $lines[] = $this->formatWeeklySummaryLine($row, '🔴');
            }
        }

        $lines[] = '';
        $lines[] = $separator;
        $lines[] = '💹 <b>Haftalik savdo aylanmasi:</b>';
        $lines[] = '💰 Jami: '.$this->formatPrice($totalVolume)." so'm";
        $lines[] = '📦 Jami bitimlar: '.$this->formatQuantity($totalDeals).' ta';
        $lines[] = '';
        $lines[] = $separator;
        $lines[] = '📈 Ko\'tarildi: '.count($gainers).' ta aksiya';
        $lines[] = '📉 Tushdi: '.count($losers).' ta aksiya';
        $lines[] = '➖ O\'zgarmadi: '.$unchangedCount.' ta aksiya';

        return implode("\n", $lines);
    }

    private function isDateWithinWeek(string $date, Carbon $weekStart, Carbon $weekEnd): bool
    {
        $day = Carbon::createFromFormat('d.m.Y', $date, self::TIMEZONE)->startOfDay();

        return $day->gte($weekStart) && $day->lte($weekEnd);
    }

    private function formatWeeklySummaryLine(array $row, string $emoji): string
    {
        $pct = $this->formatSignedWeeklyPct($row['pct']);
        $open = $this->formatPrice($row['week_open']);
        $current = $this->formatPrice($row['current']);

        return sprintf(
            '%s %-5s — %s (%s → %s so\'m)',
            $emoji,
            $row['symbol'],
            $pct,
            $open,
            $current,
        );
    }

    private function formatSignedWeeklyPct(float $pct): string
    {
        $sign = $pct >= 0 ? '+' : '−';

        return $sign.number_format(abs($pct), 2).'%';
    }

    public function sendTestAlert(): void
    {
        $stock = new Stock([
            'symbol' => 'UZINP',
            'company_name' => "O'zbekinvest EISK AJ",
        ]);

        $this->telegram->sendMessage($this->formatPriceAlert(
            $stock,
            newPrice: 2000,
            lastPrice: 1950,
            change: 50,
            pct: 2.56,
            quantity: 7,
        ));
    }

    private function shouldSendPriceAlert(array $quote, bool $priceChanged): bool
    {
        // Stocks cheaper than UZSE_MIN_PRICE are skipped (default 0: all stocks).
        return $priceChanged
            && $quote['quantity'] > 0
            && $quote['price'] >= (float) config('services.uzse.min_price', 0);
    }

    private function checkIndex(): void
    {
        $newIndex = $this->uzse->getIndex();

        if ($newIndex <= 0) {
            return;
        }

        $previousIndex = Cache::get(self::INDEX_CACHE_KEY);

        if ($previousIndex !== null && abs($newIndex - $previousIndex) > 0.5) {
            $change = $newIndex - $previousIndex;
            $isUp = $change >= 0;
            $pct = $previousIndex != 0 ? ($change / $previousIndex) * 100 : 0;

            $this->telegram->sendMessage($this->formatIndexAlert($newIndex, $previousIndex, $change, $pct, $isUp));
        }

        Cache::forever(self::INDEX_CACHE_KEY, $newIndex);
    }

    private function formatPriceAlert(
        Stock $stock,
        float $newPrice,
        float $lastPrice,
        float $change,
        float $pct,
        int $quantity,
        ?string $tradeDate = null,
    ): string {
        $isUp = $change >= 0;
        $direction = $isUp ? "Ko'tarildi" : 'Tushdi';
        $time = $this->formatTime();
        $tradeDay = $tradeDate ? trim(explode(',', $tradeDate)[0]) : null;

        return implode("\n", [
            "<b>📊 {$stock->symbol}</b>  ·  <i>{$direction}</i>",
            '',
            '🏢 <b>Kompaniya</b>',
            $this->displayCompanyName($stock),
            '',
            '─────────────────',
            '💰 <b>Joriy narx</b>',
            $this->formatMoney($newPrice).'  '.$this->formatPct($pct, $isUp),
            '',
            '📉 <b>Oldingi narx</b>',
            $this->formatMoney($lastPrice),
            '',
            ($isUp ? '📈' : '📉').' <b>Narx farqi</b>',
            $this->formatSignedMoney($change),
            '─────────────────',
            '',
            '📦 <b>Savdo miqdori:</b>  '.$this->formatQuantity($quantity).' ta',
            '📅 <b>Savdo kuni:</b>  '.($tradeDay ?? '—'),
            "🕐 <b>Xabar vaqti:</b>  {$time}  (Toshkent)",
        ]);
    }

    private function displayCompanyName(Stock $stock): string
    {
        $shortNames = [
            'UZINP' => "O'zbekinvest EISK AJ",
            'UZTL' => "O'zbektelekom AJ",
            'UZTLP' => "O'zbektelekom AJ (privilegiyali)",
        ];

        return $shortNames[$stock->symbol] ?? $stock->company_name;
    }

    private function formatIndexAlert(
        float $newIndex,
        float $previousIndex,
        float $change,
        float $pct,
        bool $isUp,
    ): string {
        $direction = $isUp ? "Ko'tarildi" : 'Tushdi';
        $time = $this->formatTime();

        return implode("\n", [
            '<b>📊 UZSE bozor indeksi</b>  ·  <i>'.$direction.'</i>',
            '',
            '─────────────────',
            '📈 <b>Joriy indeks</b>',
            $this->formatDecimal($newIndex).'  '.$this->formatPct($pct, $isUp),
            '',
            '📉 <b>Oldingi indeks</b>',
            $this->formatDecimal($previousIndex),
            '',
            ($isUp ? '📈' : '📉').' <b>Indeks farqi</b>',
            $this->formatSignedDecimal($change),
            '─────────────────',
            '',
            "🕐 <b>Vaqt:</b>  {$time}  (Toshkent)",
        ]);
    }

    private function formatTime(): string
    {
        return now()->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i');
    }

    private function formatMoney(float $value): string
    {
        return $this->formatPrice($value)." so'm";
    }

    private function formatSignedMoney(float $value): string
    {
        $sign = $value >= 0 ? '+' : '−';

        return $sign.$this->formatPrice(abs($value))." so'm";
    }

    private function formatQuantity(int $value): string
    {
        return $this->formatPrice($value);
    }

    private function formatPrice(float $value): string
    {
        if ($this->isWholeNumber($value)) {
            return number_format((int) round($value), 0, '.', ' ');
        }

        $formatted = number_format($value, 2, '.', ' ');

        return rtrim(rtrim($formatted, '0'), '.') ?: '0';
    }

    private function formatDecimal(float $value): string
    {
        return $this->formatPrice($value);
    }

    private function isWholeNumber(float $value): bool
    {
        return abs($value - round($value)) < 0.00001;
    }

    private function formatWithDecimals(float $value): string
    {
        return $this->formatPrice($value);
    }

    private function formatSignedDecimal(float $value): string
    {
        $sign = $value >= 0 ? '+' : '−';

        return $sign.$this->formatDecimal(abs($value));
    }

    private function formatPct(float $pct, bool $isUp): string
    {
        $emoji = $isUp ? '🟢' : '🔴';
        $sign = $pct >= 0 ? '+' : '−';

        return "({$emoji} {$sign}".number_format(abs($pct), 2).'%)';
    }
}

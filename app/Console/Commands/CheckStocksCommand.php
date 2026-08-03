<?php

namespace App\Console\Commands;


use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use App\Services\StockMonitorService;
use Illuminate\Console\Command;

class CheckStocksCommand extends Command
{
    protected $signature = 'stocks:check {--loop : Run continuously with 30 second intervals}';

    protected $description = 'Check UZSE stock prices and send Telegram alerts';

    public function handle(StockMonitorService $monitor): int
    {
        if ($this->option('loop')) {
            $this->info('Starting continuous monitoring (30s interval). Press Ctrl+C to stop.');

            while (true) {
                $this->runCheck($monitor);
                sleep(30);
            }
        }

        $this->runCheck($monitor);

        return self::SUCCESS;
    }

    private function runCheck(StockMonitorService $monitor): void
    {
        $this->info('START stocks:check');
        $this->info('Checking UZSE stock prices...');

        $monitor->check($this);

        $this->sendDailySummaryIfNeeded($monitor);

        $this->info('Done.');
    }
    private function sendDailySummaryIfNeeded(StockMonitorService $monitor): void
    {
        $now = Carbon::now('Asia/Tashkent');

        // Faqat ish kunlari
        if ($now->isWeekend()) {
            return;
        }

        // 16:05 dan 16:05:59 gacha
        if ($now->format('H:i') !== '16:05') {
            return;
        }

        $cacheKey = 'daily-summary-'.$now->toDateString();

        // Bugun yuborilgan bo'lsa qayta yubormaydi
        if (Cache::has($cacheKey)) {
            return;
        }

        $this->info('Sending daily summary...');

        if ($monitor->sendDailySummary($this)) {
            Cache::put($cacheKey, true, $now->copy()->endOfDay());
        }
    }
}

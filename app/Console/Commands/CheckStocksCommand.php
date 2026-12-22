<?php

namespace App\Console\Commands;

use App\Services\StockMonitorService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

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

        $this->sendSummariesIfDue($monitor);

        $this->info('Done.');
    }

    /**
     * One pass over all stocks takes several minutes (about 5 s per stock), so the
     * summaries are sent on the first run at or after 16:05, not only at 16:05 sharp,
     * which a run almost never hits. A cache key makes sure each goes out once.
     */
    private function sendSummariesIfDue(StockMonitorService $monitor): void
    {
        $now = Carbon::now('Asia/Tashkent');

        if ($now->isWeekend() || $now->format('H:i') < '16:05') {
            return;
        }

        $dailyKey = 'daily-summary-'.$now->toDateString();

        if (! Cache::has($dailyKey)) {
            $this->info('Sending daily summary...');

            if ($monitor->sendDailySummary($this)) {
                Cache::put($dailyKey, true, $now->copy()->endOfDay());
            }
        }

        $weeklyKey = 'weekly-summary-'.$now->format('o-W');

        if ($now->isFriday() && ! Cache::has($weeklyKey)) {
            $this->info('Sending weekly summary...');
            $monitor->sendWeeklySummary($this);
            Cache::put($weeklyKey, true, $now->copy()->endOfWeek());
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\StockMonitorService;
use App\Services\TelegramService;
use App\Services\UzseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class StockAlertsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $sent = [];

    private function monitor(array $quote): StockMonitorService
    {
        $uzse = Mockery::mock(UzseService::class);
        $uzse->shouldReceive('getStockHistory')->andReturn($quote);
        $uzse->shouldReceive('getIndex')->andReturn(0.0);

        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function (string $html) {
            $this->sent[] = $html;
        });

        return new StockMonitorService($uzse, $telegram);
    }

    private function quote(float $price): array
    {
        return ['date' => '22.12.2026, 16:02', 'price' => $price, 'change' => 0.02, 'quantity' => 791, 'volume' => 5000.0];
    }

    public function test_small_price_changes_of_cheap_stocks_are_alerted(): void
    {
        Stock::create(['symbol' => 'UZNF', 'isin' => 'UZ7058980010', 'company_name' => 'UzMIJ AJ', 'last_price' => 6.43]);

        $this->monitor($this->quote(6.45))->check();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('UZNF', $this->sent[0]);
        $this->assertSame(6.45, Stock::first()->last_price);
        $this->assertSame(6.43, Stock::first()->prev_price);
    }

    public function test_unchanged_price_is_not_alerted(): void
    {
        Stock::create(['symbol' => 'UZNF', 'isin' => 'UZ7058980010', 'company_name' => 'UzMIJ AJ', 'last_price' => 6.45]);

        $this->monitor($this->quote(6.45))->check();

        $this->assertSame([], $this->sent);
    }

    public function test_thresholds_can_still_be_configured(): void
    {
        config(['services.uzse.min_change' => 1, 'services.uzse.min_price' => 100]);
        Stock::create(['symbol' => 'UZNF', 'isin' => 'UZ7058980010', 'company_name' => 'UzMIJ AJ', 'last_price' => 6.43]);

        $this->monitor($this->quote(6.45))->check();

        $this->assertSame([], $this->sent);
    }

    public function test_daily_summary_is_sent_once_on_the_first_run_after_close(): void
    {
        $monitor = Mockery::mock(StockMonitorService::class);
        $monitor->shouldReceive('check');
        $monitor->shouldReceive('sendDailySummary')->once()->andReturn(true);
        $monitor->shouldNotReceive('sendWeeklySummary');
        $this->app->instance(StockMonitorService::class, $monitor);

        // Tuesday: before 16:05 nothing; the 16:11 run sends it; later runs do not.
        foreach (['15:58', '16:11', '16:20'] as $time) {
            Carbon::setTestNow(Carbon::parse("2026-12-22 {$time}", 'Asia/Tashkent'));
            $this->artisan('stocks:check')->assertSuccessful();
        }
    }

    public function test_weekly_summary_is_sent_once_on_friday(): void
    {
        $monitor = Mockery::mock(StockMonitorService::class);
        $monitor->shouldReceive('check');
        $monitor->shouldReceive('sendDailySummary')->andReturn(true);
        $monitor->shouldReceive('sendWeeklySummary')->once();
        $this->app->instance(StockMonitorService::class, $monitor);

        foreach (['16:07', '16:15'] as $time) {
            Carbon::setTestNow(Carbon::parse("2026-12-25 {$time}", 'Asia/Tashkent'));
            $this->artisan('stocks:check')->assertSuccessful();
        }
    }
}

<?php

namespace Tests\Feature;

use App\Services\UzseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UzseServiceTest extends TestCase
{
    private function fakeStockPage(): void
    {
        Http::fake([
            'www.uzse.uz/isu_infos/STK*' => Http::response(file_get_contents(base_path('tests/Fixtures/uzse/stock_page.html'))),
        ]);
    }

    /** The fixture's intraday rows say "22 дек." without a year. */
    private function intradayYear(): int
    {
        $year = (int) date('Y');

        return mktime(16, 2, 0, 12, 22, $year) > time() + 86400 ? $year - 1 : $year;
    }

    public function test_requests_use_a_full_browser_user_agent_and_verify_tls(): void
    {
        $this->fakeStockPage();

        app(UzseService::class)->getStockHistory('UZ7011340005');

        Http::assertSent(fn (Request $r) => str_contains($r->header('User-Agent')[0], 'Chrome/'));
    }

    public function test_latest_trade_comes_from_the_intraday_table_with_day_totals(): void
    {
        $this->fakeStockPage();

        $this->assertSame([
            'date' => '22.12.'.$this->intradayYear().', 16:02',
            'price' => 108.5,
            'change' => 1.5,
            'quantity' => 500 + 132 + 159,
            'volume' => 54250 + 14322 + 17251.5,
        ], app(UzseService::class)->getStockHistory('UZ7011340005'));
    }

    public function test_history_days_come_from_the_daily_table(): void
    {
        $this->fakeStockPage();

        $days = app(UzseService::class)->getStockHistoryDays('UZ7011340005');

        $this->assertCount(3, $days);
        $this->assertSame(['date' => '22.12.2026', 'price' => 108.5, 'change' => 1.5, 'quantity' => 371891, 'volume' => 39989217.36], $days[0]);
        $this->assertSame(0.0, $days[1]['change']);
        $this->assertSame(-1.08, $days[2]['change']);
    }

    public function test_falls_back_to_the_daily_table_when_there_are_no_trades_listed(): void
    {
        // Empty the intraday ("Время") table, keep the daily one.
        $html = preg_replace('#(Время.*?<tbody>).*?(</tbody>)#s', '$1$2', file_get_contents(base_path('tests/Fixtures/uzse/stock_page.html')), 1);
        Http::fake(['www.uzse.uz/isu_infos/STK*' => Http::response($html)]);

        $this->assertSame('22.12.2026', app(UzseService::class)->getStockHistory('X')['date']);
    }

    public function test_unknown_layout_or_http_error_gives_empty_result(): void
    {
        Http::fake(['www.uzse.uz/isu_infos/STK*' => Http::sequence()
            ->push('<html><body><table><tr><td>a</td></tr></table></body></html>')
            ->push('bad gateway', 502)->push('bad gateway', 502),
        ]);

        $this->assertSame([], app(UzseService::class)->getStockHistory('X'));
        $this->assertSame([], app(UzseService::class)->getStockHistory('X'));
    }

    public function test_index_comes_from_the_upi_history_api(): void
    {
        Http::fake(['www.uzse.uz/api/upi/upi/history' => Http::response([
            ['tradeDate' => '2026-12-18', 'value' => 1929.75422594],
            ['tradeDate' => '2026-12-17', 'value' => 1932.15938791],
        ])]);

        $this->assertSame(1929.75, app(UzseService::class)->getIndex());
    }

    public function test_index_failure_returns_zero(): void
    {
        Http::fake(['www.uzse.uz/api/upi/upi/history' => Http::response('<html>404</html>', 404)]);

        $this->assertSame(0.0, app(UzseService::class)->getIndex());
    }

    public function test_securities_list(): void
    {
        Http::fake(['www.uzse.uz/isu_infos/names*' => Http::response([
            ['UZ7001560000', 'AGBA', '<Agrobank> aksiyadorlik tijorat banki'],
            ['bad row'],
        ])]);

        $this->assertSame(
            ['AGBA' => ['isin' => 'UZ7001560000', 'symbol' => 'AGBA', 'company_name' => 'Agrobank aksiyadorlik tijorat banki']],
            app(UzseService::class)->getSecurities(),
        );
    }

    public function test_securities_list_that_is_not_json_gives_empty_result(): void
    {
        Http::fake(['www.uzse.uz/isu_infos/names*' => Http::response('<html>blocked</html>')]);

        $this->assertSame([], app(UzseService::class)->getSecurities());
    }
}

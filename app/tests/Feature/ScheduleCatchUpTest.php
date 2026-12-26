<?php

namespace Tests\Feature;

use App\Services\ScheduleCatchUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** cron 없는 호스팅: 늦게 불려도 놓친 예약 작업을 한 번씩 따라잡는다 */
class ScheduleCatchUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_runs_only_what_became_due_since_the_last_run_and_each_once(): void
    {
        Carbon::setTestNow('2027-01-10 03:30:00');
        $first = app(ScheduleCatchUp::class)->run();   // 처음: 지난 1분에 해당하는 것만 (매분 작업)
        $this->assertContains('nft:retry', $first);
        $this->assertNotContains('points:reconcile', $first);
        $this->assertSame([], app(ScheduleCatchUp::class)->run());   // 같은 분에 또 불려도 다시 돌지 않는다

        // 2시간 동안 방문이 없었다 → 그 사이의 새벽 작업을 따라잡는다. 매분 작업도 120번이 아니라 한 번.
        Carbon::setTestNow('2027-01-10 05:30:00');
        $ran = app(ScheduleCatchUp::class)->run();
        foreach (['points:expire', 'points:reconcile', 'points:anchor --seal', 'points:anchor-verify --chain', 'nft:retry'] as $cmd) {
            $this->assertSame(1, count(array_keys($ran, $cmd, true)), $cmd);
        }
        $this->assertNotContains('settlements:run-due', $ran);   // 06:00 작업은 아직
        $this->assertSame(1, \App\Models\PointDailyStat::count());   // 실제로 돌았다 (대사 결과가 남았다)

        Carbon::setTestNow('2027-01-10 05:31:00');
        $this->assertNotContains('points:reconcile', app(ScheduleCatchUp::class)->run());
    }

    public function test_web_requests_trigger_it_only_when_enabled_and_at_most_once_a_minute(): void
    {
        $this->get('/')->assertOk();
        $this->assertNull(Cache::get('siren:schedule:last-run'));   // 기본은 꺼짐

        config(['siren.web_cron' => true]);
        Carbon::setTestNow('2027-01-10 12:00:00');
        $this->get('/')->assertOk();
        $this->assertSame(now()->timestamp, Cache::get('siren:schedule:last-run'));
        Carbon::setTestNow('2027-01-10 12:00:30');
        $this->get('/')->assertOk();
        $this->assertSame(Carbon::parse('2027-01-10 12:00:00')->timestamp, Cache::get('siren:schedule:last-run'));   // 1분 안에는 다시 안 돈다
        $this->assertSame(0, Artisan::call('schedule:catch-up'));
    }
}

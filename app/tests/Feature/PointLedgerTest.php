<?php

namespace Tests\Feature;

use App\Models\PointAccount;
use App\Models\PointDailyStat;
use App\Models\PointEntry;
use App\Models\PointLot;
use App\Services\OrderException;
use App\Services\Points\PointLedger;
use App\Services\Points\PointLimitGuard;
use App\Services\Points\PointReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** 유상 포인트 원장: 적립·사용·취소 복구·소멸·검증·한도 */
class PointLedgerTest extends TestCase
{
    use RefreshDatabase;

    private PointLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = app(PointLedger::class);
    }

    private function reason(\Closure $work): ?string
    {
        try {
            $work();
        } catch (OrderException $e) {
            return $e->reason;
        }

        return null;
    }

    private function assertClean(PointAccount $account): void
    {
        $this->assertSame([], $this->ledger->verify($account->fresh()));
    }

    public function test_credit_is_recorded_once_per_origin(): void
    {
        $m = $this->makeMember();
        $first = $this->ledger->credit($m, 30000, 'charge:PC1', now()->addYears(5), 'PC1');
        $again = $this->ledger->credit($m, 30000, 'charge:PC1', now()->addYears(5), 'PC1');   // 결제대행사 통지가 또 왔다

        $this->assertSame($first->id, $again->id);
        $acc = $this->ledger->account($m);
        $this->assertSame(30000, $acc->balance);
        $this->assertSame(1, PointLot::count());
        $this->assertSame(1, PointEntry::count());
        $this->assertSame(['charge', 30000, 30000, 1], [$first->type, $first->amount, $first->balance_after, $first->seq]);
        // 같은 출처인데 금액이 다르면 조용히 넘어가지 않는다
        $this->assertSame('point_idem_conflict', $this->reason(fn () => $this->ledger->credit($m, 50000, 'charge:PC1')));
        $this->assertClean($acc);
    }

    public function test_amount_must_be_a_positive_integer_within_limit(): void
    {
        $m = $this->makeMember();
        foreach ([0, -1, -30000, PointLedger::MAX_AMOUNT + 1] as $bad) {
            $this->assertSame('point_amount', $this->reason(fn () => $this->ledger->credit($m, $bad, 'charge:bad'.$bad)));
        }
        $this->ledger->credit($m, 10000, 'charge:PC1');
        foreach ([0, -1, -10000] as $bad) {
            $this->assertSame('point_amount', $this->reason(fn () => $this->ledger->spend($m, $bad, 'ORD'.$bad)));
        }
        $this->assertSame(10000, $this->ledger->account($m)->balance);
        $this->assertSame(1, PointEntry::count());
    }

    public function test_spend_uses_soonest_expiring_lot_first_and_never_overdraws(): void
    {
        $m = $this->makeMember();
        $this->ledger->credit($m, 10000, 'charge:LATE', now()->addYears(5));
        $this->ledger->credit($m, 10000, 'charge:SOON', now()->addDays(10));
        $this->ledger->credit($m, 5000, 'charge:NEVER');   // 유효기간 없음 → 맨 마지막

        $spend = $this->ledger->spend($m, 13000, 'ORD-1');
        $left = PointLot::pluck('remaining', 'origin');
        $this->assertSame([0, 7000, 5000], [$left['charge:SOON'], $left['charge:LATE'], $left['charge:NEVER']]);
        $this->assertSame('depleted', PointLot::where('origin', 'charge:SOON')->value('status'));
        $this->assertSame([-13000, 12000], [$spend->amount, $spend->balance_after]);

        // 같은 주문이 다시 들어와도 한 번만 차감
        $this->assertSame($spend->id, $this->ledger->spend($m, 13000, 'ORD-1')->id);
        $this->assertSame(12000, $this->ledger->account($m)->balance);

        // 잔액보다 많이는 못 쓴다 — 아무것도 바뀌지 않는다
        $this->assertSame('point_short', $this->reason(fn () => $this->ledger->spend($m, 12001, 'ORD-2')));
        $this->assertSame(12000, $this->ledger->account($m)->balance);
        $this->ledger->spend($m, 12000, 'ORD-3');
        $this->assertSame(0, $this->ledger->account($m)->balance);
        $this->assertSame('point_short', $this->reason(fn () => $this->ledger->spend($m, 1, 'ORD-4')));
        $this->assertClean($this->ledger->account($m));
    }

    public function test_expired_but_not_yet_swept_lot_cannot_be_spent(): void
    {
        $m = $this->makeMember();
        $this->ledger->credit($m, 10000, 'charge:OLD', now()->addDay());
        $this->travel(2)->days();
        $this->assertSame('point_short', $this->reason(fn () => $this->ledger->spend($m, 1000, 'ORD-1')));
    }

    public function test_restore_returns_to_original_lots_and_is_capped_by_the_spend(): void
    {
        $m = $this->makeMember();
        $this->ledger->credit($m, 10000, 'charge:SOON', now()->addDays(10));
        $this->ledger->credit($m, 10000, 'charge:LATE', now()->addYears(5));
        $this->ledger->spend($m, 15000, 'ORD-1');   // SOON 10000 + LATE 5000

        $r1 = $this->ledger->restore('ORD-1', 6000, 'ORD-1:item1');   // 부분 취소: 늦게 만료되는 묶음부터 채운다
        $this->assertSame([10000, 1000], [PointLot::where('origin', 'charge:LATE')->value('remaining'), PointLot::where('origin', 'charge:SOON')->value('remaining')]);
        $this->assertSame($r1->id, $this->ledger->restore('ORD-1', 6000, 'ORD-1:item1')->id);   // 같은 취소가 또 와도 한 번
        $this->assertSame(11000, $this->ledger->account($m)->balance);

        $this->assertSame('point_over_restore', $this->reason(fn () => $this->ledger->restore('ORD-1', 9001, 'ORD-1:rest')));
        $this->ledger->restore('ORD-1', 9000, 'ORD-1:rest');
        $this->assertSame(20000, $this->ledger->account($m)->balance);
        $this->assertSame(['active', 10000], [PointLot::where('origin', 'charge:SOON')->value('status'), PointLot::where('origin', 'charge:SOON')->value('remaining')]);
        $this->assertSame('point_over_restore', $this->reason(fn () => $this->ledger->restore('ORD-1', 1, 'ORD-1:extra')));
        $this->assertSame('point_no_spend', $this->reason(fn () => $this->ledger->restore('ORD-NONE', 1, 'x')));
        $this->assertClean($this->ledger->account($m));
    }

    public function test_expiry_removes_due_lots_once_and_restore_after_expiry_gets_grace(): void
    {
        $m = $this->makeMember();
        $this->ledger->credit($m, 10000, 'charge:SOON', now()->addDays(10));
        $this->ledger->credit($m, 10000, 'charge:LATE', now()->addYears(5));
        $this->ledger->spend($m, 4000, 'ORD-1');   // SOON 에서 4000

        $this->travel(11)->days();
        $this->assertSame(1, $this->ledger->expireDue());
        $this->assertSame(0, $this->ledger->expireDue());   // 두 번 소멸하지 않는다
        $this->assertSame(10000, $this->ledger->account($m)->balance);
        $this->assertSame(['expired', 0], [PointLot::where('origin', 'charge:SOON')->value('status'), PointLot::where('origin', 'charge:SOON')->value('remaining')]);
        $this->assertSame(-6000, PointEntry::where('type', 'expire')->sole()->amount);

        // 만료 뒤에 주문이 취소됐다 → 원래 묶음으로 돌려주되 30일 유예
        $this->ledger->restore('ORD-1', 4000, 'ORD-1:cancel');
        $lot = PointLot::where('origin', 'charge:SOON')->first();
        $this->assertSame(['active', 4000], [$lot->status, $lot->remaining]);
        $this->assertTrue($lot->expires_at->isSameDay(now()->addDays(30)));
        $this->assertSame(14000, $this->ledger->account($m)->balance);

        $this->travel(31)->days();
        $this->assertSame(1, $this->ledger->expireDue());
        $this->assertSame(10000, $this->ledger->account($m)->balance);
        $this->assertClean($this->ledger->account($m));
    }

    public function test_ledger_rows_cannot_be_edited_or_deleted_through_the_model(): void
    {
        $entry = $this->ledger->credit($this->makeMember(), 10000, 'charge:PC1');
        try {
            $entry->update(['amount' => 99999]);
            $this->fail('고쳐졌다');
        } catch (LogicException) {
        }
        try {
            $entry->delete();
            $this->fail('지워졌다');
        } catch (LogicException) {
        }
        $entry->refresh()->update(['batch_id' => 7]);   // 체인에 묶을 때의 표시는 허용
        $this->assertSame(10000, $entry->fresh()->amount);
    }

    public function test_reconcile_freezes_tampered_accounts_and_records_daily_totals(): void
    {
        $good = $this->makeMember('01011110001');
        $balanceHacked = $this->makeMember('01011110002');
        $rowHacked = $this->makeMember('01011110003');
        $lotHacked = $this->makeMember('01011110004');
        foreach ([$good, $balanceHacked, $rowHacked, $lotHacked] as $i => $m) {
            $this->ledger->credit($m, 20000, 'charge:PC'.$i);
            $this->ledger->spend($m, 5000, 'ORD-'.$i);
        }
        $this->ledger->restore('ORD-0', 1000, 'ORD-0:part');

        // DB 를 직접 건드린 경우들
        DB::table('point_accounts')->where('member_id', $balanceHacked->id)->increment('balance', 100000);
        DB::table('point_entries')->where('idem_key', 'spend:ORD-2')->update(['reason' => '조작']);
        DB::table('point_lots')->where('origin', 'charge:PC3')->update(['remaining' => 20000]);

        $stat = app(PointReconciler::class)->run();

        $this->assertSame(3, $stat->mismatches);
        $this->assertSame('active', $this->ledger->account($good)->status);
        foreach ([$balanceHacked, $rowHacked, $lotHacked] as $m) {
            $acc = $this->ledger->account($m);
            $this->assertSame('frozen', $acc->status, "member {$m->id}");
            $this->assertStringContainsString('일일 대사 불일치', $acc->frozen_reason);
            $this->assertSame('point_frozen', $this->reason(fn () => $this->ledger->spend($m, 1000, 'ORD-after-'.$m->id)));
        }
        $this->assertSame([80000, 20000, 1000, 0], [$stat->charged, $stat->spent, $stat->restored, $stat->expired]);
        $this->assertSame(4, $stat->accounts);
        $this->assertSame(80000, $stat->issued_year);
        $this->assertSame(1, PointDailyStat::count());

        // 다시 돌려도 같은 날 집계는 한 줄
        app(PointReconciler::class)->run();
        $this->assertSame(1, PointDailyStat::count());
    }

    public function test_limit_guard_blocks_charging_near_the_exemption_caps(): void
    {
        $guard = app(PointLimitGuard::class);
        $m = $this->makeMember();
        $acc = $this->ledger->account($m);

        config(['siren.points.enabled' => false]);
        $this->assertSame('point_disabled', $this->reason(fn () => $guard->assertCanCharge($acc, 10000)));

        config(['siren.points.enabled' => true, 'siren.points.hold_cap' => 500000,
            'siren.points.exempt_balance_cap' => 1_000_000, 'siren.points.exempt_yearly_cap' => 100_000_000]);
        $guard->assertCanCharge($acc, 100000);
        $this->assertSame('point_hold_cap', $this->reason(fn () => $guard->assertCanCharge($acc, 500001)));

        // 발행잔액이 한도의 60%, 80%, 90% 를 넘어갈 때
        $this->ledger->credit($m, 600000, 'charge:A');
        $this->assertSame('warn60', $guard->usage()['level']);
        config(['siren.points.hold_cap' => 10_000_000]);
        $this->ledger->credit($this->makeMember('01011110009'), 200000, 'charge:B');
        $this->assertSame(['warn80', true], [$guard->usage()['level'], $guard->usage()['charging_allowed']]);
        $guard->assertCanCharge(null, 99999);                                                       // 899,999 → 아직 90% 미만
        $this->assertSame('point_limit', $this->reason(fn () => $guard->assertCanCharge(null, 100000)));   // 900,000 → 90% 도달
        $this->ledger->credit($this->makeMember('01011110008'), 100000, 'charge:C');
        $this->assertSame(['blocked', false], [$guard->usage()['level'], $guard->usage()['charging_allowed']]);

        // 다 써서 잔액이 줄어도, 연간 발행액 한도는 따로 본다
        config(['siren.points.exempt_balance_cap' => 3_000_000_000, 'siren.points.exempt_yearly_cap' => 1_000_000]);
        $this->assertSame('blocked', $guard->usage()['level']);
        $this->assertSame(900000, $guard->usage()['issued_year']);
    }

    public function test_admin_screens_show_usage_and_account_ledger_to_super_admin_only(): void
    {
        $m = $this->makeMember('01011112222');
        $this->ledger->credit($m, 30000, 'charge:PC1', now()->addYears(5), 'PC1');
        $this->ledger->spend($m, 12000, 'ORD-77');
        app(PointReconciler::class)->run();
        $acc = $this->ledger->account($m);

        $this->get(route('admin.points.index'))->assertRedirect();   // 로그인 안 함
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'vendor']))->get(route('admin.points.index'))->assertForbidden();

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin']));
        $this->get(route('admin.points.index'))->assertOk()->assertSee('18,000원')->assertSee('꺼져 있어요')->assertSee('이상 없음');
        $this->get(route('admin.points.show', $acc))->assertOk()->assertSee('charge:PC1')->assertSee('ORD-77')->assertSee('-12,000')->assertSee('이상 없음');

        \Illuminate\Support\Facades\DB::table('point_accounts')->where('id', $acc->id)->update(['balance' => 999999]);
        $this->get(route('admin.points.show', $acc))->assertOk()->assertSee('어긋남');
    }

    public function test_frozen_account_still_receives_credit_but_cannot_spend(): void
    {
        $m = $this->makeMember();
        $this->ledger->credit($m, 10000, 'charge:PC1');
        $this->ledger->account($m)->update(['status' => 'frozen']);
        $this->ledger->credit($m, 5000, 'charge:PC2');   // 고객은 이미 돈을 냈다
        $this->assertSame(15000, $this->ledger->account($m)->balance);
        $this->assertSame('point_frozen', $this->reason(fn () => $this->ledger->spend($m, 1000, 'ORD-1')));
    }
}

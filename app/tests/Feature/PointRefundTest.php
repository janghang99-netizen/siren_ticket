<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\PointRefund;
use App\Models\User;
use App\Services\OrderException;
use App\Services\Points\PointLedger;
use App\Services\Points\PointRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 유상 포인트 환급: 수수료 규칙 · 신청 즉시 차감 · 입금 완료 · 반려/철회 복구 · 화면 */
class PointRefundTest extends TestCase
{
    use RefreshDatabase;

    private PointLedger $ledger;
    private PointRefundService $refunds;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = app(PointLedger::class);
        $this->refunds = app(PointRefundService::class);
    }

    private function ask(Member $m, int $amount): PointRefund
    {
        return $this->refunds->request($m, $amount, '국민', '123-456-7890', $m->name);
    }

    public function test_fee_rules_per_charge(): void
    {
        $m = $this->makeMember('01044440001');
        // ① 충전 7일 이내: 안 썼든 조금 썼든 남은 금액은 수수료 없음
        $this->ledger->credit($m, 50000, 'charge:A');
        $this->assertSame([50000, 0, 50000], array_values(array_slice($this->refunds->quote($m, 50000), 0, 3)));
        $this->ledger->spend($m, 10000, 'order:X1');
        $q = $this->refunds->quote($m, 40000);
        $this->assertSame([0, 'in_period'], [$q['fee'], $q['lines'][0]['rule']]);

        // ② 7일이 지나고 60% 미만으로 쓴 건(5만원 이하): 남은 금액의 10%
        $this->travel(8)->days();
        $q = $this->refunds->quote($m, 40000);
        $this->assertSame([4000, 36000, 'fee'], [$q['fee'], $q['payout'], $q['lines'][0]['rule']]);

        // ③ 60% 이상 쓴 건: 남은 금액은 수수료 없음
        $this->ledger->spend($m, 20000, 'order:X2');
        $q = $this->refunds->quote($m, 20000);
        $this->assertSame([0, 'mostly_used'], [$q['fee'], $q['lines'][0]['rule']]);

        // ④ 5만원을 넘는 충전 건은 5%
        $this->ledger->credit($m, 100000, 'charge:B');
        $this->travel(8)->days();
        $q = $this->refunds->quote($m, 120000);
        $this->assertSame([5000, 115000], [$q['fee'], $q['payout']]);
        $this->assertSame(['mostly_used', 'fee'], array_column($q['lines'], 'rule'));

        // ⑤ 일부 환급으로 수수료 없는 구간을 만들 수 없다 (환급은 '사용'이 아니다)
        $n = $this->makeMember('01044440002');
        $this->ledger->credit($n, 100000, 'charge:C');
        $this->travel(8)->days();
        $r = $this->ask($n, 70000);
        $this->assertSame(3500, $r->fee);
        $this->refunds->markPaid($r, 1);
        $this->assertSame(1500, $this->refunds->quote($n, 30000)['fee']);

        // ⑥ 소액(1만원 이하)은 80% 기준, 운영사 사정이면 수수료 없음
        $s = $this->makeMember('01044440003');
        $this->ledger->credit($s, 10000, 'charge:D');
        $this->travel(8)->days();
        $this->ledger->spend($s, 7000, 'order:X3');
        $this->assertSame(300, $this->refunds->quote($s, 3000)['fee']);
        $this->assertSame(0, $this->refunds->quote($s, 3000, true)['fee']);
        $this->ledger->spend($s, 1000, 'order:X4');
        $this->assertSame(0, $this->refunds->quote($s, 2000)['fee']);
    }

    public function test_request_takes_points_at_once_and_paid_or_reverted_exactly_once(): void
    {
        $m = $this->makeMember('01044440004');
        $this->ledger->credit($m, 50000, 'charge:A');
        $this->ledger->spend($m, 5000, 'order:X1');
        $this->travel(8)->days();

        $r = $this->ask($m, 45000);
        $this->assertSame([45000, 4500, 40500, 'requested'], [$r->amount, $r->fee, $r->payout, $r->status]);
        $this->assertSame(0, $this->ledger->account($m)->balance);
        $this->assertNotSame('123-456-7890', DB::table('point_refunds')->value('bank_account'));   // 암호화 저장
        $this->assertSame('123-456-7890', $r->fresh()->bank_account);

        // 처리 중에는 또 신청할 수 없고, 뺀 포인트는 쓸 수 없다
        $this->ledger->credit($m, 1000, 'charge:B');
        $this->assertSame('refund_pending', $this->reasonOf(fn () => $this->ask($m, 1000)));

        // 반려 → 원래 충전 건으로 복구, 계좌번호 삭제. 두 번 처리 불가
        $r = $this->refunds->reject($r, 1, '예금주 불일치');
        $this->assertSame(['rejected', null], [$r->status, $r->bank_account]);
        $this->assertSame(46000, $this->ledger->account($m)->balance);
        $this->assertSame('bad_transition', $this->reasonOf(fn () => $this->refunds->markPaid($r, 1)));

        // 다시 신청 → 철회 → 다시 신청 → 입금 완료
        $r2 = $this->ask($m, 46000);
        $this->refunds->withdraw($r2);
        $this->assertSame(46000, $this->ledger->account($m)->balance);
        $r3 = $this->refunds->markPaid($this->ask($m, 46000), 1, '12-26 이체');
        $this->assertSame(['paid', '123-456-7890'], [$r3->status, $r3->bank_account]);
        $this->assertSame('bad_transition', $this->reasonOf(fn () => $this->refunds->reject($r3, 1, 'x')));
        $this->assertSame(0, $this->ledger->account($m)->balance);
        $this->assertSame([], $this->ledger->verify($this->ledger->account($m)));

        // 거절: 잔액 초과 · 동결
        $this->assertSame('point_short', $this->reasonOf(fn () => $this->ask($m, 1)));
        $this->ledger->credit($m, 5000, 'charge:C');
        $this->ledger->account($m)->update(['status' => 'frozen']);
        $this->assertSame('point_frozen', $this->reasonOf(fn () => $this->ask($m, 5000)));
        $this->assertSame(1, PointRefund::where('status', 'paid')->count());
    }

    public function test_member_and_admin_screens(): void
    {
        $m = $this->actingAsMember($this->makeMember('01044440005'));
        $this->ledger->credit($m, 30000, 'charge:A');
        $this->ledger->spend($m, 3000, 'order:X1');
        $this->travel(8)->days();
        $this->get(route('member.points'))->assertOk()->assertSee('환급 신청');
        $this->get(route('member.points.refund'))->assertOk()->assertSee('27,000')->assertSee('24,300');   // 10% 수수료 2,700
        $this->get(route('policy', 'points'))->assertOk()->assertSee('제6조 (환급)')->assertDontSee('좌석 티켓 (회사 직접 판매)');
        $this->get(route('policy', 'refund'))->assertOk()->assertSee('좌석 티켓 (회사 직접 판매)')->assertDontSee('제6조 (환급)');

        $form = ['amount' => 27000, 'bank_name' => '국민', 'bank_account' => '123-456-7890', 'bank_holder' => '팬', 'agree' => 1];
        $this->post(route('member.points.refund'), $form + ['password' => 'wrong-password'])->assertSessionHasErrors('password');
        $this->post(route('member.points.refund'), ['bank_account' => 'abc', 'password' => 'siren-pass-2026'] + $form)->assertSessionHasErrors('bank_account');
        $this->assertSame(0, PointRefund::count());
        $this->post(route('member.points.refund'), $form + ['password' => 'siren-pass-2026'])->assertRedirect(route('member.points'));
        $r = PointRefund::firstOrFail();
        $this->assertSame([27000, 2700, 24300], [$r->amount, $r->fee, $r->payout]);
        $this->get(route('member.points.refund'))->assertOk()->assertSee('처리 중인 신청')->assertSee('******7890')->assertDontSee('123-456-7890');

        // 다른 회원은 남의 신청을 취소할 수 없다
        $other = $this->makeMember('01044440006');
        $this->actingAsMember($other);
        $this->post(route('member.points.refund.withdraw', $r))->assertNotFound();

    }

    public function test_admin_sees_full_account_pays_and_masks_afterwards(): void
    {
        $m = $this->makeMember('01044440007');
        $this->ledger->credit($m, 30000, 'charge:A');
        $this->ledger->spend($m, 3000, 'order:X1');
        $this->travel(8)->days();
        $r = $this->ask($m, 27000);
        $this->get(route('admin.points.refunds.index'))->assertRedirect();   // 로그인 안 함
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->get(route('admin.points.refunds.index'))->assertForbidden();

        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        $this->get(route('admin.points.refunds.index'))->assertOk()->assertSee($r->request_no)->assertSee('123-456-7890')->assertSee('24,300');
        $this->get(route('admin.points.index'))->assertOk()->assertSee('입금 대기 1건');
        $this->post(route('admin.points.refunds.reject', $r), [])->assertSessionHasErrors('memo');
        $this->post(route('admin.points.refunds.pay', $r), ['memo' => '이체 완료'])->assertSessionHasNoErrors();
        $this->assertSame(['paid', $admin->id], [$r->fresh()->status, $r->fresh()->processed_by]);
        $this->get(route('admin.points.refunds.index', ['status' => 'paid']))->assertOk()->assertSee('******7890')->assertDontSee('123-456-7890');
    }

    private function reasonOf(\Closure $work): string
    {
        try {
            $work();
        } catch (OrderException $e) {
            return $e->reason;
        }

        return 'ok';
    }
}

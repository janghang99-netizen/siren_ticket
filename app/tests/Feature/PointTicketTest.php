<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Member;
use App\Models\SeatSection;
use App\Models\Ticket;
use App\Services\OrderException;
use App\Services\OrderService;
use App\Services\Points\PointLedger;
use App\Services\TicketService;
use App\Services\TicketTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 티켓을 유상 포인트로 결제: 티켓별 배분 · 취소 수수료를 뺀 복구 · 양도 뒤 취소 · 공연 취소 · 거절 */
class PointTicketTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;
    private SeatSection $section;
    private PointLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['siren.points.enabled' => true]);
        $this->ledger = app(PointLedger::class);
        $this->makeEvent(20);
    }

    private function makeEvent(int $daysAhead): void
    {
        $this->event = Event::create(['slug' => 'pt-'.$daysAhead, 'name' => '월드투어', 'artist' => '아스테리아', 'venue' => '서울 아레나',
            'starts_at' => now()->addDays($daysAhead), 'sales_open_at' => now()->subDay(), 'max_per_buyer' => 2]);
        $this->section = SeatSection::create(['event_id' => $this->event->id, 'code' => 'A1', 'name' => 'A1', 'tier' => 'R', 'price' => 99000,
            'capacity' => 50, 'ring' => 1, 'start_deg' => 0, 'end_deg' => 30]);
    }

    private function buy(Member $m, int $qty, int $point)
    {
        return app(TicketService::class)->purchase($this->event, $this->section, $qty, $m->name, $m->phone, now(), member: $m, pointUse: $point);
    }

    private function balance(Member $m): int
    {
        return $this->ledger->account($m)->balance;
    }

    public function test_points_are_split_across_tickets_and_each_cancel_returns_its_own_share(): void
    {
        $m = $this->actingAsMember($this->makeMember('01066660001'));
        $this->ledger->credit($m, 150000, 'charge:T1');
        $this->get(route('concerts.show', $this->event))->assertOk()->assertSee('모두 쓰기')->assertSee('150,000');

        $this->post(route('concerts.purchase', $this->event), ['section_id' => $this->section->id, 'qty' => 2, 'agree_terms' => 1, 'point_use' => 100001])
            ->assertRedirect(route('tickets'));
        [$a, $b] = Ticket::orderBy('id')->get()->all();
        $this->assertSame(100001, $a->point_used + $b->point_used);
        $this->assertSame(198000 - 100001, $a->paid_amount + $b->paid_amount);
        $this->assertSame(99000, $a->point_used + $a->paid_amount);
        $this->assertSame(49999, $this->balance($m));

        // 20일 전: 수수료 없음 → 그 장의 포인트 몫과 카드 결제분이 그대로 돌아온다
        $ta = app(TicketService::class)->cancelByBuyer($a);
        $this->assertSame([$a->point_used, $a->paid_amount, 0], [$ta->point_refunded, $ta->refund_amount, $ta->cancel_fee]);
        $this->assertSame(49999 + $a->point_used, $this->balance($m));
        app(TicketService::class)->cancel($b);
        $this->assertSame(150000, $this->balance($m));
        $this->assertSame([], $this->ledger->verify($this->ledger->account($m)));
        $this->get(route('tickets'))->assertOk()->assertSee('환원');
    }

    public function test_cancel_fee_is_taken_from_card_money_first_then_points(): void
    {
        $this->makeEvent(5);   // 6~3일 전: 수수료 20% = 19,800원
        $m = $this->makeMember('01066660002');
        $this->ledger->credit($m, 300000, 'charge:T1');

        $full = $this->buy($m, 1, 99000)->first();           // 전액 포인트
        $t = app(TicketService::class)->cancelByBuyer($full);
        $this->assertSame([19800, 0, 79200], [$t->cancel_fee, $t->refund_amount, $t->point_refunded]);
        $this->assertSame(300000 - 19800, $this->balance($m));

        $mixed = $this->buy($m, 1, 90000)->first();          // 포인트 90,000 + 카드 9,000
        $t = app(TicketService::class)->cancelByBuyer($mixed);
        $this->assertSame([19800, 0, 79200], [$t->cancel_fee, $t->refund_amount, $t->point_refunded]);   // 카드 9,000 + 포인트 10,800 이 수수료

        $light = $this->buy($m, 1, 10000)->first();          // 포인트 10,000 + 카드 89,000
        $t = app(TicketService::class)->cancelByBuyer($light);
        $this->assertSame([19800, 69200, 10000], [$t->cancel_fee, $t->refund_amount, $t->point_refunded]);
        $this->assertSame([], $this->ledger->verify($this->ledger->account($m)));
    }

    public function test_transferred_ticket_and_event_cancel_return_points_to_the_payer(): void
    {
        $payer = $this->makeMember('01066660003', attrs: ['name' => '김보내']);
        $other = $this->makeMember('01066660004', attrs: ['name' => '이받음', 'email' => 'o@example.com']);
        $this->ledger->credit($payer, 200000, 'charge:T1');
        [$a, $b] = $this->buy($payer, 2, 198000)->all();
        app(TicketTransferService::class)->transfer($a, $payer, $other);

        $res = app(TicketService::class)->cancelEvent($this->event, '아티스트 사정', app(OrderService::class));
        $this->assertSame(2, $res['tickets']);
        $this->assertSame(200000, $this->balance($payer));
        $this->assertSame(0, $this->ledger->account($other)->balance);
    }

    public function test_refused_purchases_leave_no_ticket_no_seat_and_no_point_change(): void
    {
        $m = $this->makeMember('01066660005');
        $this->ledger->credit($m, 50000, 'charge:T1');
        $try = function (int $point): string {
            try {
                $this->buy(Member::where('phone', '01066660005')->first(), 1, $point);
            } catch (OrderException $e) {
                return $e->reason;
            }

            return 'ok';
        };
        $this->assertSame('point_over', $try(99001));
        $this->assertSame('point_short', $try(50001));
        $this->assertSame('point_member', $try(-1));
        config(['siren.points.enabled' => false]);
        $this->assertSame('point_disabled', $try(1000));
        $this->actingAsMember($m);
        $this->get(route('concerts.show', $this->event))->assertOk()->assertDontSee('모두 쓰기');

        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, $this->section->fresh()->sold);
        $this->assertSame(50000, $this->balance($m));
        $this->assertSame('ok', $try(0));
    }
}

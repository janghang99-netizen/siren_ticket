<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Event;
use App\Models\Member;
use App\Models\SeatSection;
use App\Models\Ticket;
use App\Models\TicketToken;
use App\Models\TicketTransfer;
use App\Services\Benefits\BenefitService;
use App\Services\Nft\NftTicketService;
use App\Services\OrderException;
use App\Services\TicketService;
use App\Services\TicketTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 운영사 경유 티켓 양도: 주인 바꾸기 · NFT 소각 후 재발행 · 규칙(횟수·마감·매수 제한) · 환불은 결제한 사람에게 */
class TicketTransferTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;
    private SeatSection $section;
    private Member $from;
    private Member $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = Event::create(['slug' => 'gift-show', 'name' => '월드투어', 'artist' => '아스테리아', 'venue' => '서울 아레나',
            'starts_at' => now()->addDays(20), 'sales_open_at' => now()->subDay(), 'max_per_buyer' => 2]);
        $this->section = SeatSection::create(['event_id' => $this->event->id, 'code' => 'A1', 'name' => 'A1', 'tier' => 'R', 'price' => 99000,
            'capacity' => 50, 'ring' => 1, 'start_deg' => 0, 'end_deg' => 30]);
        $this->from = $this->makeMember('01011112222', attrs: ['name' => '김보내']);
        $this->to = $this->makeMember('01033334444', attrs: ['name' => '이받음', 'email' => 'to@example.com']);
    }

    private function buy(Member $member, int $qty = 1)
    {
        return app(TicketService::class)->purchase($this->event, $this->section, $qty, $member->name, $member->phone, now(), member: $member);
    }

    private function transfer(Ticket $ticket, ?Member $from = null, ?Member $to = null): TicketTransfer
    {
        return app(TicketTransferService::class)->transfer($ticket, $from ?? $this->from, $to ?? $this->to);
    }

    public function test_transfer_changes_owner_burns_old_token_and_mints_new_one_to_recipient_wallet(): void
    {
        $t = $this->buy($this->from)->first();
        $oldToken = $t->token;

        $record = $this->transfer($t);

        $t = $t->fresh();
        $this->assertSame($this->to->id, $t->member_id);
        $this->assertSame($this->to->customer_id, $t->customer_id);
        $this->assertSame($this->from->customer_id, $t->payer_customer_id);
        $this->assertSame('이받음', $t->holder_name);
        $this->assertSame('01033334444', $t->holder_phone);
        $this->assertSame(1, $t->transfer_count);
        $this->assertSame('paid', $t->status);

        // 이전 토큰은 소각, 새 토큰은 받는 사람 지갑으로 (번호도 다르다)
        $this->assertSame('burned', $oldToken->fresh()->status);
        $this->assertNotNull($oldToken->fresh()->burn_tx);
        $new = $t->token;
        $this->assertNotSame($oldToken->id, $new->id);
        $this->assertNotSame($oldToken->token_id, $new->token_id);
        $this->assertSame('minted', $new->status);
        $this->assertSame(CustomerWallet::where('customer_id', $this->to->customer_id)->value('address'), $new->owner_address);
        $this->assertNotSame($oldToken->owner_address, $new->owner_address);
        $this->assertFalse($new->transferable);   // 체인에서는 여전히 양도 불가

        $this->assertSame($oldToken->id, $record->from_token_id);
        $this->assertSame($new->id, $record->to_token_id);
        $this->assertSame(1, TicketTransfer::count());
        $this->getJson(route('nft.metadata', $new->token_id))->assertOk();
    }

    public function test_only_recipient_can_enter_after_transfer(): void
    {
        $t = $this->buy($this->from)->first();
        $this->transfer($t);

        $this->actingAsMember($this->from);
        $this->getJson(route('tickets.entry-code', $t))->assertNotFound();

        $this->actingAsMember($this->to);
        $code = $this->getJson(route('tickets.entry-code', $t))->assertOk()->json('code');
        $in = app(NftTicketService::class)->checkIn($code);
        $this->assertSame('used', $in->status);
        $this->assertSame('used', $t->fresh()->token->status);
    }

    public function test_received_ticket_cannot_be_transferred_again_or_cancelled_by_recipient(): void
    {
        $t = $this->buy($this->from)->first();
        $this->transfer($t);
        $third = $this->makeMember('01055556666');

        try {
            $this->transfer($t->fresh(), $this->to, $third);
            $this->fail('다시 양도되면 안 된다');
        } catch (OrderException $e) {
            $this->assertSame('transfer_blocked', $e->reason);
        }
        try {
            app(TicketService::class)->cancelByBuyer($t->fresh());
            $this->fail('받은 사람이 취소하면 안 된다');
        } catch (OrderException $e) {
            $this->assertSame('transferred', $e->reason);
        }
        $this->assertSame('paid', $t->fresh()->status);
    }

    public function test_rules_not_owner_used_cancelled_cutoff_and_recipient_limit(): void
    {
        $svc = app(TicketTransferService::class);
        [$a, $b] = $this->buy($this->from, 2)->all();

        // 남의 티켓
        $this->assertNotNull($svc->blockedReason($a, $this->to));
        // 입장한 티켓
        $a->update(['status' => 'used']);
        $this->assertStringContainsString('입장한', $svc->blockedReason($a->fresh(), $this->from));
        $a->update(['status' => 'paid']);
        // 공연 시작 3시간 전 마감
        $this->event->update(['starts_at' => now()->addHours(2)]);
        $this->assertStringContainsString('3시간 전', $svc->blockedReason($a->fresh(), $this->from));
        $this->event->update(['starts_at' => now()->addDays(20)]);
        $this->assertNull($svc->blockedReason($a->fresh(), $this->from));

        // 받는 사람도 1인 매수 제한 (2매): 이미 2매 가진 사람에게는 못 준다
        $this->buy($this->to, 2);
        try {
            $this->transfer($a->fresh());
            $this->fail('매수 제한을 넘으면 안 된다');
        } catch (OrderException $e) {
            $this->assertSame('buyer_limit', $e->reason);
        }
        $this->assertSame($this->from->id, $a->fresh()->member_id);
        $this->assertSame(0, TicketTransfer::count());

        // 기능을 끄면 막힌다
        config(['siren.ticket_transfer.enabled' => false]);
        $this->assertNotNull($svc->blockedReason($b->fresh(), $this->from));
    }

    public function test_refund_of_used_mileage_goes_back_to_payer_when_operator_cancels(): void
    {
        $payer = Customer::find($this->from->customer_id);
        $admin = \App\Models\User::factory()->create();
        app(BenefitService::class)->adjustMileage($payer, 5000, '테스트 적립', $admin->id);
        \App\Models\Setting::put(['mileage_min_use' => '1000', 'mileage_use_max_rate' => '50']);

        $t = app(TicketService::class)->purchase($this->event, $this->section, 1, $this->from->name, $this->from->phone, now(),
            mileageUse: 3000, member: $this->from)->first();
        $this->assertSame(2000, $payer->fresh()->mileage_balance);

        $this->transfer($t);
        $cancelled = app(TicketService::class)->cancel($t->fresh());   // 운영사 취소 = 전액

        $this->assertSame(96000, $cancelled->refund_amount);
        $this->assertSame(5000, $payer->fresh()->mileage_balance);                                  // 결제한 사람에게 복구
        $this->assertSame(0, Customer::find($this->to->customer_id)->mileage_balance);              // 받은 사람에게 가지 않는다
        $this->assertSame('burned', $t->fresh()->token->status);                                    // 새 토큰도 소각
    }

    public function test_web_flow_check_shows_masked_name_then_transfer_moves_ticket_between_lists(): void
    {
        $t = $this->buy($this->from)->first();
        $this->actingAsMember($this->from);
        $this->withSession(['member_session_version' => $this->from->session_version, 'ticket_nos' => [$t->ticket_no]]);

        $this->postJson(route('tickets.transfer.check', $t), ['to' => '01099990000'])->assertStatus(422)->assertJsonPath('code', 'recipient_not_found');
        $this->postJson(route('tickets.transfer.check', $t), ['to' => $this->from->phone])->assertStatus(422)->assertJsonPath('code', 'recipient_self');
        $res = $this->postJson(route('tickets.transfer.check', $t), ['to' => 'to@example.com'])->assertOk()->assertJsonPath('name', '이*음');
        $this->assertStringNotContainsString('01033334444', $res->getContent());
        $this->get(route('tickets'))->assertOk()->assertSee('티켓 양도하기');

        $this->post(route('tickets.transfer', $t), ['to' => '010-3333-4444'])->assertRedirect(route('tickets'));

        // 보낸 사람: 티켓은 사라지고 '양도한 티켓'에 남는다. 세션에 번호가 남아 있어도 취소할 수 없다
        $this->get(route('tickets'))->assertOk()->assertSee('양도한 티켓')->assertSee('이*음')->assertDontSee($t->ticket_no);
        $this->post(route('tickets.cancel', $t))->assertNotFound();
        $this->post(route('tickets.transfer', $t), ['to' => '010-3333-4444'])->assertNotFound();

        // 받은 사람: 내 티켓에 보이고, 다시 양도·취소 버튼은 없다
        $this->actingAsMember($this->to);
        $this->get(route('tickets'))->assertOk()->assertSee($t->ticket_no)->assertSee('양도받은 티켓이에요')
            ->assertDontSee('티켓 양도하기')->assertDontSee('예매 취소 ·');
    }

    public function test_guest_and_other_member_cannot_transfer(): void
    {
        $t = $this->buy($this->from)->first();
        $this->post(route('tickets.transfer', $t), ['to' => '01033334444'])->assertRedirect();   // 로그인으로
        $this->actingAsMember($this->to);
        $this->post(route('tickets.transfer', $t), ['to' => '01055556666'])->assertNotFound();
        $this->assertSame($this->from->id, $t->fresh()->member_id);
    }
}

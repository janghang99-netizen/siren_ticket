<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\PointEntry;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\OrderService;
use App\Services\Points\PointLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 매장 주문을 유상 포인트로 결제: 일부·전액 · 취소/만료/환불 시 복구 · 꺼짐·비회원·부족·동결 */
class PointOrderTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Product $coffee;
    private PointLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put(['ticketing_enabled' => '0']);
        config(['siren.points.enabled' => true]);
        $vendor = Vendor::create(['name' => '도본팡', 'state' => 'approved']);
        $this->store = Store::create(['vendor_id' => $vendor->id, 'code' => 'arena1', 'name' => 'Do BON PAIN', 'commission_rate' => 10]);
        $this->coffee = Product::create(['store_id' => $this->store->id, 'name' => '아메리카노', 'price' => 4500, 'stock' => 100]);
        $this->ledger = app(PointLedger::class);
    }

    private function order(int $qty, ?int $point): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('shop.order', $this->store), array_filter([
            'agree_terms' => true, 'items' => [['product_id' => $this->coffee->id, 'qty' => $qty]], 'point_use' => $point,
        ], fn ($v) => $v !== null));
    }

    private function balance($member): int
    {
        return $this->ledger->account($member)->balance;
    }

    public function test_partial_point_payment_leaves_the_rest_for_card_and_keeps_vendor_settlement_whole(): void
    {
        $m = $this->actingAsMember($this->makeMember('01055550001'));
        $this->ledger->credit($m, 10000, 'charge:P1');
        $this->get(route('shop.menu', $this->store))->assertOk()->assertSee('모두 쓰기')->assertSee('10,000');

        $res = $this->order(2, 3000)->assertOk();
        $order = Order::firstOrFail();
        $this->assertSame([9000, 3000, 6000, OrderStatus::Pending], [$order->total_amount, $order->point_used, $order->paid_amount, $order->status]);
        $this->assertSame(route('orders.pay', $order), $res->json('pay_url'));
        $this->assertSame(7000, $this->balance($m));
        $this->get(route('orders.pay', $order))->assertOk()->assertSee('카드로 6,000원 결제')->assertSee('포인트 3,000');
        // 업체 정산은 포인트로 낸 금액을 빼지 않는다 (포인트는 이미 받은 돈)
        $this->assertSame(9000, $order->vendorBase());

        $this->post(route('orders.confirm', $order));
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);

        // 구매자 취소 → 포인트가 원래 묶음으로 돌아온다. 두 번 불려도 한 번만.
        app(OrderService::class)->cancelByBuyer($order->fresh());
        $this->assertSame(10000, $this->balance($m));
        $this->assertSame(1, PointEntry::where('type', 'restore')->count());
        $this->assertSame([], $this->ledger->verify($this->ledger->account($m)));
        $this->get(route('member.points'))->assertOk()->assertSee('10,000')->assertSee('취소 환원')->assertSee('-3,000');
    }

    public function test_full_point_payment_confirms_without_card_step(): void
    {
        $m = $this->actingAsMember($this->makeMember('01055550002'));
        $this->ledger->credit($m, 10000, 'charge:P1');

        $res = $this->order(2, 9000)->assertOk();
        $order = Order::firstOrFail();
        $this->assertSame([9000, 0, OrderStatus::Paid, 'POINT'], [$order->point_used, $order->paid_amount, $order->status, $order->pg_tid]);
        $this->assertSame(route('orders.show', $order), $res->json('pay_url'));
        $this->assertSame(1000, $this->balance($m));

        // 수령 뒤 운영사 환불에서도 포인트가 돌아온다
        $orders = app(OrderService::class);
        foreach ([OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::PickedUp] as $to) {
            $order = $orders->transition($order->fresh(), $to);
        }
        $orders->adminRefund($order->fresh(), '상품 문제');
        $this->assertSame(10000, $this->balance($m));
    }

    public function test_unpaid_order_that_expires_gives_points_back(): void
    {
        $m = $this->actingAsMember($this->makeMember('01055550003'));
        $this->ledger->credit($m, 5000, 'charge:P1');
        $this->order(2, 5000)->assertOk();
        $this->assertSame(0, $this->balance($m));

        $this->travel((int) config('siren.pending_ttl_minutes') + 1)->minutes();
        $this->assertSame(1, app(OrderService::class)->expirePending());
        $this->assertSame(5000, $this->balance($m));
    }

    public function test_refused_cases_leave_no_order_and_no_point_change(): void
    {
        // 비회원
        $this->order(1, 1000)->assertStatus(422);
        $m = $this->actingAsMember($this->makeMember('01055550004'));
        $this->ledger->credit($m, 3000, 'charge:P1');
        $this->order(1, 3001)->assertJsonPath('code', 'point_short');   // 잔액보다 많이
        $this->order(1, -1)->assertStatus(422);
        $this->ledger->credit($m, 10000, 'charge:P2');
        $this->order(1, 4501)->assertJsonPath('code', 'point_over');    // 결제 금액보다 많이
        $this->ledger->account($m)->update(['status' => 'frozen']);
        $this->order(1, 1000)->assertJsonPath('code', 'point_frozen');
        $this->ledger->account($m)->update(['status' => 'active']);
        config(['siren.points.enabled' => false]);
        $this->order(1, 1000)->assertJsonPath('code', 'point_disabled');
        $this->get(route('shop.menu', $this->store))->assertOk()->assertDontSee('모두 쓰기');

        $this->assertSame(0, Order::count());
        $this->assertSame(13000, $this->balance($m));
        $this->assertSame(100, $this->coffee->fresh()->stock);   // 재고도 그대로
        $this->order(1, null)->assertOk();                        // 포인트 없이는 평소대로 주문된다
    }
}

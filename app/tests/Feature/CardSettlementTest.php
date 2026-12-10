<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Settlement;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OrderWebhookSender;
use App\Services\PgSettlementService;
use App\Services\SettlementReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 원본 다담다 2026-11-20~21 정산 변경: EIS 결제수단 · 페이레터 불러오기 · 카드결제 기준 정산 보고서 · 원샷 판매자 정산 */
class CardSettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Vendor $vendor;
    private Store $store;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-21 12:00:00'));   // 정산예정일·확정 판정이 오늘 기준이라 날짜 고정
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->vendor = Vendor::create(['name' => '도봉빵 (Do BON PAIN)', 'state' => 'approved', 'commission_rate' => 8.5]);
        $this->store = Store::create(['vendor_id' => $this->vendor->id, 'code' => 'dobonpang', 'name' => '도봉빵', 'commission_rate' => 8.5]);
        config(['siren.payletter' => ['url' => 'https://pl.test', 'clients' => [
            ['client_id' => 'online1', 'search_key' => 'k1', 'kind' => 'online'],
            ['client_id' => 'online2', 'search_key' => 'k2', 'kind' => 'online'],
            ['client_id' => 'term1', 'search_key' => 'k3', 'kind' => 'terminal', 'store_code' => 'dobonpang'],
        ]]]);
    }

    private function order(string $no, int $amount, string $pay, string $at, int $status = 5, array $extra = []): Order
    {
        return Order::create(['order_no' => $no, 'pickup_code' => str_pad((string) ++$this->seq, 4, '0', STR_PAD_LEFT), 'store_id' => $this->store->id,
            'status' => $status, 'pay_method' => $pay, 'total_amount' => $amount, 'commission_rate' => 8.5, 'created_at' => $at, 'picked_up_at' => $at] + $extra);
    }

    private function pg(string $day, int $amount, bool $terminal = true, string $orderNo = '', string $tid = '', string $tm = '', string $appr = ''): void
    {
        app(PgSettlementService::class)->insertRows($this->vendor->id, null, [[
            'tid' => $tid ?: 'T'.(++$this->seq), 'approved_on' => $day, 'kind' => $terminal ? 'terminal' : 'online',
            'order_no' => $orderNo, 'status' => $amount > 0 ? '승인' : '취소', 'amount' => $amount, 'evt_time' => $tm, 'approval_no' => $appr,
        ]]);
        DB::table('settle_pg_loads')->updateOrInsert(['vendor_id' => $this->vendor->id, 'label' => 'test'], ['approved_to' => '2026-12-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_eis_rows_carry_pay_method_label(): void
    {
        $this->assertSame('카드', OrderWebhookSender::payMethodLabel('card'));
        $this->assertSame('카드', OrderWebhookSender::payMethodLabel('pos_card'));
        $this->assertSame('현금', OrderWebhookSender::payMethodLabel('pos_cash'));
        $this->assertSame('이체', OrderWebhookSender::payMethodLabel('pos_transfer'));
        $this->assertSame('현금', OrderWebhookSender::payMethodLabel('마일리지결제', '[현금] 소금빵'));
        $this->assertSame('이체', OrderWebhookSender::payMethodLabel('마일리지결제', '[계좌이체] 소금빵'));
        $this->assertSame('카드', OrderWebhookSender::payMethodLabel('마일리지결제', '소금빵'));
        $this->assertSame('이체', OrderWebhookSender::payMethodLabel('무통장입금'));
        $this->assertSame('카드', OrderWebhookSender::payMethodLabel('카카오페이'));
        $this->assertSame('', OrderWebhookSender::payMethodLabel(''));

        $o = $this->order('D-1', 5000, 'pos_cash', '2026-11-12 10:00:00');
        $o->items()->create(['product_id' => \App\Models\Product::create(['store_id' => $this->store->id, 'name' => '소금빵', 'price' => 5000])->id,
            'name' => '소금빵', 'unit_price' => 5000, 'qty' => 1, 'line_total' => 5000]);
        $this->assertSame('현금', OrderWebhookSender::payloadRows($o->fresh())[0]['pay_method']);
    }

    /** 원본 검증값: 도봉빵 카드 3,898,960 → 이용료 8.5%·부가세 10% → 실제 송금 3,534,407 (옛 주문 기준 3,591,688) */
    public function test_card_basis_payout_matches_original_transfer(): void
    {
        $this->pg('2026-06-09', 3_000_000);
        $this->pg('2026-11-05', 898_960);
        $c = app(PgSettlementService::class)->cardSettle($this->vendor, '2026-06-09', '2026-11-05');
        $this->assertTrue($c['ok']);
        $this->assertSame(3_898_960, $c['card']);
        $this->assertSame(331_412, $c['fee']);
        $this->assertSame(33_141, $c['vat']);
        $this->assertSame(3_534_407, $c['pay']);   // round(card − fee − vat), 반올림 전 값으로
        $this->assertFalse(app(PgSettlementService::class)->cardSettle(Vendor::create(['name' => '빈 업체']), '2026-06-09', '2026-11-05')['ok']);
    }

    public function test_payletter_day_load_keeps_own_orders_terminal_rows_and_dedupes(): void
    {
        $this->order('MINE-1', 12000, 'card', '2026-11-12 09:00:00');
        Http::fake(function (HttpRequest $r) {
            $this->assertSame('PLKEY '.['online1' => 'k1', 'online2' => 'k2', 'term1' => 'k3'][$r['client_id']], $r->header('Authorization')[0]);
            $this->assertSame('20261112', $r['date']);
            $this->assertSame('settle', $r['date_type']);
            $list = match ($r['client_id']) {
                'online1' => [
                    ['tid' => 'O1', 'cid' => 'A1', 'transaction_date' => '2026-11-12 09:00:01', 'status_code' => '0', 'amount' => '12000', 'order_no' => 'MINE-1', 'pgcode' => 'creditcard'],
                    ['tid' => 'O2', 'cid' => 'A2', 'transaction_date' => '2026-11-12 09:10:00', 'status_code' => '0', 'amount' => '9000', 'order_no' => 'OTHER-9', 'pgcode' => 'creditcard'],
                ],
                'online2' => [],
                'term1' => [
                    ['tid' => 'K1', 'cid' => 'B1', 'transaction_date' => '2026-11-12 11:00:00', 'status_code' => '0', 'amount' => '7000', 'order_no' => '', 'pgcode' => 'terminal'],
                    ['tid' => 'K0', 'cid' => 'B0', 'transaction_date' => '2026-11-10 11:00:00', 'cancel_date' => '2026-11-12 08:30:00', 'status_code' => '1', 'amount' => '3000', 'order_no' => '', 'pgcode' => 'terminal'],
                    ['tid' => 'K9', 'cid' => 'B9', 'transaction_date' => '2026-11-12 12:00:00', 'status_code' => '2', 'amount' => '500', 'order_no' => '', 'pgcode' => 'terminal'],
                ],
            };

            return Http::response(['list' => $list], 200);
        });

        $this->actingAs($this->admin);
        $res = $this->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $this->vendor->id, 'date' => '2026-11-12', 'label' => '불러오기'])
            ->assertOk()->assertJson(['ok' => true, 'got' => 3, 'new' => 3, 'partial' => 1, 'other' => 1])->json();
        $this->assertSame(3, DB::table('settle_pg_rows')->count());
        $this->assertSame(-3000, (int) DB::table('settle_pg_rows')->where('tid', 'K0')->value('amount'));   // 취소 = −금액, 원 결제일
        $this->assertSame('2026-11-10', substr(DB::table('settle_pg_rows')->where('tid', 'K0')->value('approved_on'), 0, 10));
        $load = DB::table('settle_pg_loads')->find($res['load_id']);
        $this->assertSame('2026-11-10', substr($load->approved_from, 0, 10));
        $this->assertSame('2026-11-12', substr($load->approved_to, 0, 10));
        $this->assertSame(['2026-11-12', '2026-11-12'], [substr($load->queried_from, 0, 10), substr($load->queried_to, 0, 10)]);   // 확정 판정용 조회 범위

        // 결제 시각: 승인 줄 = 승인 시각, 취소 줄 = 취소 시각
        $this->assertSame('2026-11-12 11:00:00', DB::table('settle_pg_rows')->where('tid', 'K1')->value('evt_time'));
        $this->assertSame('2026-11-12 08:30:00', DB::table('settle_pg_rows')->where('tid', 'K0')->value('evt_time'));
        DB::table('settle_pg_rows')->where('tid', 'K1')->update(['evt_time' => '']);   // 칸 추가 전에 저장된 줄 흉내

        // 다시 불러와도 중복 저장 없음 · 비어 있던 결제 시각만 채움
        $this->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $this->vendor->id, 'date' => '2026-11-12'])->assertJson(['got' => 3, 'new' => 0]);
        $this->assertSame(3, DB::table('settle_pg_rows')->count());
        $this->assertSame('2026-11-12 11:00:00', DB::table('settle_pg_rows')->where('tid', 'K1')->value('evt_time'));

        // 단말기 가맹점은 그 매장 업체에서만 부른다
        $other = Vendor::create(['name' => '다른 업체']);
        Store::create(['vendor_id' => $other->id, 'code' => 'zzz', 'name' => '다른 매장']);
        $this->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $other->id, 'date' => '2026-11-12'])->assertJson(['got' => 0, 'other' => 2]);

        $this->deleteJson(route('admin.settlements.pg-load.destroy', [$this->vendor, $res['load_id']]))->assertJson(['ok' => true, 'deleted' => 3]);
        $this->assertSame(0, DB::table('settle_pg_rows')->count());
    }

    public function test_load_without_keys_is_refused(): void
    {
        config(['siren.payletter' => ['url' => '', 'clients' => []]]);
        $this->actingAs($this->admin)->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $this->vendor->id, 'date' => '2026-11-12'])
            ->assertStatus(422)->assertJson(['ok' => false]);
    }

    /** 원본 최종판(a4fec1b2): 종합 요약 → 대사 결과 → 결제·정산 내역 한 표(주문 1건 1줄 + 페이레터 연결) → 표 읽는 법 */
    public function test_report_reconciles_orders_with_payletter_in_one_table(): void
    {
        $settled = ['settled_at' => '2026-11-05 09:00:00'];
        $this->order('OLD-1', 10000, 'pos_card', '2026-11-03 10:00:00', 6, $settled);
        $this->order('CASH-0', 2000, 'pos_cash', '2026-11-03 11:00:00', 6, $settled);       // 정산완료 현금 = 송금 없음
        $this->order('ON-1', 12000, '카카오페이', '2026-11-10 09:00:00');
        $this->order('C-1', 5000, 'pos_card', '2026-11-10 14:00:00');                         // 같은 금액 승인 2건 → 가까운 시각
        $this->order('CASH-1', 6000, 'pos_cash', '2026-11-11 12:00:00');
        $this->order('X-1', 8000, '카카오페이', '2026-11-11 09:59:00', 14);                   // 환불 — 주문 목록(2~6)에는 없음
        $this->order('D-1', 4000, 'pos_card', '2026-11-12 10:00:00');                         // (가) 다음 날 결제
        $this->order('S-1', 9000, 'pos_card', '2026-11-12 11:00:00');                         // (나) 2건 나눠 결제
        $this->order('J-1', 2500, 'pos_card', '2026-11-12 12:00:00');                         // (다) 2건 합쳐 결제
        $this->order('J-2', 3500, 'pos_card', '2026-11-12 12:30:00');
        $this->order('PREP-1', 3000, 'pos_card', '2026-11-12 13:00:00', 3);                   // 수령 전 · 승인 없음
        $this->order('OUT-1', 9999, 'pos_card', '2026-11-20 10:00:00');                       // 기간 밖
        Settlement::create(['vendor_id' => $this->vendor->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-04', 'order_count' => 2,
            'gross_amount' => 12000, 'commission_amount' => 0, 'payout_amount' => 12000]);
        Order::whereIn('order_no', ['OLD-1', 'CASH-0'])->update(['settlement_id' => Settlement::first()->id]);
        $this->pg('2026-11-03', 10000, true, 'T000000001', '', '2026-11-03 10:01:00', 'A-OLD');
        $this->pg('2026-11-10', 12000, false, 'ON-1', '', '2026-11-10 09:00:30');
        $this->pg('2026-11-10', 5000, true, '', '', '2026-11-10 09:00:00', 'A-FAR');
        $this->pg('2026-11-10', 5000, true, '', '', '2026-11-10 13:58:00', 'A-NEAR');
        $this->pg('2026-11-11', 8000, false, 'X-1', 'X1', '2026-11-11 10:00:00');
        $this->pg('2026-11-11', -8000, false, 'X-1', 'X1', '2026-11-11 11:00:00');
        $this->pg('2026-11-11', 1500, true, '', '', '2026-11-11 15:00:00');
        $this->pg('2026-11-11', -1500, true, '', '', '2026-11-11 15:05:00');
        $this->pg('2026-11-13', 4000, true, '', '', '2026-11-13 09:00:00');
        $this->pg('2026-11-12', 2000, true, '', '', '2026-11-12 11:00:00');
        $this->pg('2026-11-12', 7000, true, '', '', '2026-11-12 11:01:00');
        $this->pg('2026-11-12', 6000, true, '', '', '2026-11-12 12:31:00');

        $b = app(SettlementReport::class)->build($this->vendor, '2026-11-01', '2026-11-13', 8.5, '', true);   // [승인 없음 보기] 상태
        $r = $b['report'];
        $this->assertSame('도봉빵', $b['store']);   // 상호 끝 괄호 제거
        $P = fn ($rows) => SettlementReport::plain($rows);
        $row = function (string $no, string $st = '승인') use ($r, $P) {
            foreach ($P($r['rows']) as $x) {
                if (str_starts_with((string) $x[3], $no) && $x[2] === $st) {
                    return $x;
                }
            }
            $this->fail("줄 없음: {$no} {$st}");
        };

        // 종합 요약
        $sm = array_column($P($r['sm']), null, 0);
        $this->assertSame(['카드 승인', 9, 37000, 10000, 27000, 40500], $sm['카드 승인']);
        $this->assertSame(['카드 취소', 1, '-', '-', '-', -1500], $sm['카드 취소']);
        $this->assertSame(['온라인 승인', 2, 20000, 0, 12000, 20000], $sm['온라인 승인']);
        $this->assertSame(['온라인 취소', 1, -8000, '-', '-', -8000], $sm['온라인 취소']);
        $this->assertSame(['현금', 2, 8000, 2000, 6000, '-'], $sm['현금']);
        $this->assertSame(['합계', 15, 57000, 12000, 45000, 51000], $sm['합계']);
        $this->assertSame(['EIS 매출 (수령완료·정산완료 주문)', 9, 54000, '', '', ''], $sm['EIS 매출 (수령완료·정산완료 주문)']);
        $this->assertSame((int) round(51000 - 51000 * 0.085 * 1.1), $r['pay']);
        $last = fn ($b) => $P($b['report']['sm'])[count($b['report']['sm']) - 1][4];
        $this->assertSame('지급할 정산금액', $last($b));
        $this->assertSame('정산 송금 완료 금액', $last(app(SettlementReport::class)->build($this->vendor, '2026-11-01', '2026-11-04', 8.5, 'done')));

        // 대사 결과
        $chk = $P($r['chk']);
        $this->assertSame(['1건', 3000], array_slice($chk[0], 1, 2));     // 승인 없는 카드 주문 = PREP-1
        $this->assertSame(['3줄', 5000], array_slice($chk[1], 1, 2));     // POS에 없는 카드 결제 = 09:00 5,000 + 1,500 승인·취소
        $this->assertSame(['3건', 19000], array_slice($chk[2], 1, 2));    // 하루 차이 1 · 나눠 1 · 합쳐 1
        $this->assertStringContainsString('하루 차이 1건 · 이틀 차이 0건 · 나눠 결제 1건 · 합쳐 결제 1건', $chk[2][3]);
        $this->assertSame(['0건', 0], array_slice($chk[3], 1, 2));        // 현금 입력 → 카드 승인 연결 없음
        $this->assertSame(['1건', 3000], array_slice($chk[4], 1, 2));     // 다담다 − EIS = PREP-1 (환불 X-1 은 승인−취소 0원이라 빠짐)
        $this->assertStringContainsString('2026-11-12 13:00 카드 3,000원 (아직 수령완료 전)', $chk[4][3]);

        // 내역 표 (7칸)
        $this->assertSame(['결제일', '결제종류', '상태', "구매번호\n결제번호\n승인번호", '다담다결제 / EIS', '원샷 처리일', '페이레터 정산'], $P([$r['head']])[0]);
        $this->assertSame(['2026-11-03 10:00', '카드', '승인', "OLD-1\n결제 T000000001\n승인 A-OLD", 10000, '2026-11-05', 10000], $row('OLD-1'));
        $this->assertSame('2026-11-05 (송금 없음)', $row('CASH-0')[5]);
        $this->assertSame('-', $row('CASH-0')[6]);
        $this->assertSame(['온라인(카카오페이)', 12000, '', 12000], [$row('ON-1')[1], $row('ON-1')[4], $row('ON-1')[5], $row('ON-1')[6]]);
        $this->assertSame("C-1\n승인 A-NEAR", $row('C-1')[3]);                                 // 같은 날 같은 금액 중 가장 가까운 시각
        $this->assertSame(['2026-11-10 09:00', '카드', '승인', '승인 A-FAR', 'POS에 없음', '', 5000], $row('승인 A-FAR'));
        $this->assertSame(['2026-11-11 10:00', '온라인(카카오페이)', '승인', 'X-1', '8,000 (EIS 제외)', '', 8000], $row('X-1'));
        $this->assertSame(['2026-11-11 11:00', '온라인(카카오페이)', '취소', 'X-1', '-8,000 (EIS 제외)', '', -8000], $row('X-1', '취소'));
        $this->assertSame('4,000 (11-13 결제)', $row('D-1')[6]);
        $this->assertSame('9,000 (나눠 결제 2건)', $row('S-1')[6]);
        $this->assertSame('6,000 (2건 합쳐 결제)', $row('J-1')[6]);
        $this->assertSame('합쳐 결제 (12:00 줄에 포함)', $row('J-2')[6]);
        $this->assertSame(['3,000 (EIS 제외)', '승인 없음 (현금·이체 추정)'], [$row('PREP-1')[4], $row('PREP-1')[6]]);
        // 줄 순서: 11-11 = 환불 승인 → 그 취소 → 현금 → 단말기 승인 → 그 취소 → 소계
        $d11 = array_values(array_filter($P($r['rows']), fn ($x) => str_starts_with((string) $x[0], '2026-11-11')));
        $this->assertSame([['승인', 8000], ['취소', -8000], ['승인', '-'], ['승인', 1500], ['취소', -1500], ['', 0]], array_map(fn ($x) => [$x[2], $x[6]], $d11));
        $this->assertSame('2026-11-11 소계', $d11[5][0]);
        $this->assertNotContains('OUT-1', array_map(fn ($x) => strtok((string) $x[3], "\n"), $P($r['rows'])));

        $this->actingAs($this->admin)->get(route('admin.settlements.report', ['vendor' => $this->vendor->id, 'from' => '2026-11-01', 'to' => '2026-11-13', 'nopg' => 1]))
            ->assertOk()->assertSee('도봉빵 정산 보고서')->assertSeeInOrder(['종합 요약', '대사 결과', '결제·정산 내역', '표 읽는 법'])
            ->assertSee('id="srNoBtn"', false)->assertSee('승인 없음 (현금·이체 추정)')->assertSee('승인 없음 빼기');

        // 원본 e7a843d2: 기본은 "승인 없음" 줄을 뺀다 — 내역·요약 다담다결제에서 빠지고, 정산금은 그대로
        $h = app(SettlementReport::class)->build($this->vendor, '2026-11-01', '2026-11-13', 8.5)['report'];
        $hs = array_column($P($h['sm']), null, 0);
        $this->assertSame(['카드 승인', 8, 34000, 10000, 24000, 40500], $hs['카드 승인']);
        $this->assertSame(['합계', 14, 54000, 12000, 42000, 51000], $hs['합계']);
        $this->assertSame($r['pay'], $h['pay']);
        $this->assertNotContains('PREP-1', array_map(fn ($x) => strtok((string) $x[3], "\n"), $P($h['rows'])));
        $hc = $P($h['chk']);
        $this->assertSame(['1건', 3000], array_slice($hc[0], 1, 2));                                  // 뺀 건수·금액은 대사 결과에 남는다
        $this->assertStringContainsString('다담다결제 금액에서 뺐습니다', $hc[0][3]);
        $this->assertStringContainsString('차이 없음', $hc[4][3]);                                   // 수령 전이라 EIS 에도 없던 주문
        $this->assertNotContains('승인 없음 (현금·이체 추정)', array_column($h['help'], 0));
        $this->get(route('admin.settlements.report', ['vendor' => $this->vendor->id, 'from' => '2026-11-01', 'to' => '2026-11-13']))
            ->assertOk()->assertSee('승인 없음 보기')->assertDontSee('승인 없음 (현금·이체 추정)');
        $res = $this->get(route('admin.settlements.report.export', ['vendor' => $this->vendor->id, 'from' => '2026-11-01', 'to' => '2026-11-13']))->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($tmp, $res->getContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $this->assertSame(1, substr_count($zip->getFromName('xl/workbook.xml'), '<sheet '));   // 시트 1개
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        foreach (['종합 요약', '대사 결과', '결제·정산 내역', '지급할 정산금액', '6,000 (2건 합쳐 결제)'] as $t) {
            $this->assertStringContainsString($t, $xml);
        }
        $zip->close();
        @unlink($tmp);
    }

    public function test_oneshot_pending_list_shows_card_basis_and_settles_vendor(): void
    {
        $this->order('OLD-1', 10000, 'pos_card', '2026-11-01 10:00:00', 6);      // 이전 정산 → 다음 묶음은 11/02 부터
        $this->order('NEW-1', 20000, 'pos_card', '2026-11-05 10:00:00');
        $this->order('NEW-2', 5000, 'pos_cash', '2026-11-06 10:00:00');
        $this->pg('2026-11-01', 10000);
        $this->pg('2026-11-04', 3000);                                            // 주문 없는 날 카드결제도 기간에 포함
        $this->pg('2026-11-05', 20000);

        $pg = app(PgSettlementService::class);
        $this->assertSame(['2026-11-02', '2026-11-06'], $pg->pendingWindow($this->vendor));
        $this->assertSame(['2026-11-03', '2026-11-06'], $pg->pendingWindow($this->vendor, '2026-11-03'));

        $this->actingAs($this->admin)->get(route('admin.settlements.index'))->assertOk()
            ->assertSee('원샷 판매자 정산 대기목록')->assertSee('카드결제 기준')
            ->assertSee(number_format((int) round(23000 - 23000 * 0.085 * 1.1)))     // 카드 23,000 기준 정산금액
            ->assertSee('주문 기준');

        $this->post(route('admin.settlements.oneshot', $this->vendor))->assertRedirect();
        $s = Settlement::firstOrFail();
        $this->assertSame(2, $s->order_count);                                     // 정산 처리는 기존 계산 그대로 (주문 2건)
        $this->assertSame(25000, $s->gross_amount);
        $this->assertSame(0, Order::where('status', 5)->count());
        // 완료목록: 첫 정산서는 첫 주문일과 PG 첫 승인일 중 빠른 날부터
        $this->assertSame(['2026-11-01', '2026-11-06'], $pg->bundleWindow($s));
        $this->get(route('admin.settlements.index'))->assertOk()->assertSee('정산 완료목록')->assertSee('src=done', false);
        // 정산서 상세: 카드 기준 금액·설명·보고서 버튼 (지급액은 정산서 값 그대로)
        $this->get(route('admin.settlements.show', $s))->assertOk()->assertSee('카드결제 기준 정산금액')
            ->assertSee(number_format((int) round(33000 - 33000 * 0.085 * 1.1)))->assertSee(number_format($s->payout_amount));
    }

    /** 원본 #7: 원샷 판매자 정산 = 정산예정일(주문일 + 5일)이 지난 수령완료 주문만 — 대기목록·엑셀·[정산완료] 같은 대상, 나머지는 노란 상자 */
    public function test_oneshot_settles_only_orders_past_due_date(): void
    {
        $this->vendor->update(['bank_name' => '테스트은행', 'bank_account' => '000-00-000000', 'account_holder' => '도봉빵']);
        $this->assertSame('7', \App\Models\Setting::get('settle_due_days'));      // 기본값 = 원본 실서버 설정 (2026-11-21 5→7일)
        \App\Models\Setting::put(['settle_due_days' => 5]);                       // 아래 날짜는 5일 기준
        $this->order('DUE-1', 10000, 'pos_card', '2026-11-15 10:00:00');          // 정산예정일 11-20
        $this->order('DUE-2', 7000, 'pos_card', '2026-11-16 23:00:00');           // 11-21 = 오늘 → 대상
        $this->order('WAIT-1', 3000, 'pos_card', '2026-11-17 01:00:00');          // 11-22 → 아직
        $this->order('WAIT-2', 4000, 'pos_card', '2026-11-19 09:00:00');          // 11-24 → 아직

        $this->assertSame('2026-11-17 00:00:00', PgSettlementService::dueCutoff()->toDateTimeString());
        $this->assertSame(['2026-11-15', '2026-11-16'], app(PgSettlementService::class)->pendingWindow($this->vendor));   // [보고서] 끝 = 대상 주문의 마지막 주문일

        $this->actingAs($this->admin)->get(route('admin.settlements.index', ['all' => 1]))->assertOk()
            ->assertSee('정산예정일이 아직 안 된 수령완료 주문')
            ->assertSee('<span class="num">7,000</span>원 (가장 빠른 정산예정일 <span class="num">2026-11-22</span>)', false)
            ->assertSee('주문일 2026-11-15 ~ 2026-11-16')->assertSee('17,000');

        $csv = $this->get(route('admin.settlements.oneshot.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('000-00-000000', $csv);
        $this->assertStringContainsString(',17000,', $csv);                       // 엑셀도 대상(17,000)만
        $this->assertStringNotContainsString('24000', $csv);

        $this->post(route('admin.settlements.oneshot', $this->vendor))->assertRedirect();
        $s = Settlement::firstOrFail();
        $this->assertSame(2, $s->order_count);
        $this->assertSame(17000, $s->gross_amount);
        $this->assertEqualsCanonicalizing(['WAIT-1', 'WAIT-2'], Order::where('status', 5)->pluck('order_no')->all());   // 정산예정일 전 주문은 그대로

        $this->get(route('admin.settlements.index', ['all' => 1]))->assertOk()
            ->assertSee('업체에게 정산할 내역이 없어요')->assertSee('정산예정일이 아직 안 된 수령완료 주문');   // 대상이 없어도 노란 상자

        // 설정을 바꾸면 그 기준으로 (0일 = 수령완료 즉시 대상)
        \App\Models\Setting::put(['settle_due_days' => 0]);
        $this->assertSame(2, app(\App\Services\SettlementService::class)->pendingByVendor()->first()['count']);
    }

    /** 원본에서 옮겨 온 수령완료 주문도 원샷 대상 — 정산예정일은 원본 저장값(옛 주문 5일), 노란 상자 줄 수 = 상품 줄 */
    public function test_imported_orders_use_stored_due_date_and_lines_count(): void
    {
        $bread = \App\Models\Product::create(['store_id' => $this->store->id, 'name' => '빵', 'price' => 1000]);
        $imp = fn (string $no, int $amt, string $at, string $due, int $lines) => tap($this->order($no, $amt, 'pos_card', $at, 5, ['imported_from' => 'dadamda', 'settle_due_on' => $due]),
            function (Order $o) use ($lines, $amt, $bread) {
                for ($i = 0; $i < $lines; $i++) {
                    $o->items()->create(['product_id' => $bread->id, 'name' => '빵', 'unit_price' => intdiv($amt, $lines), 'qty' => 1, 'line_total' => intdiv($amt, $lines), 'dine_option' => '포장']);
                }
            });
        $imp('IMP-1', 10000, '2026-11-16 11:00:00', '2026-11-21', 2);   // 저장된 예정일 = 오늘 → 대상 (설정 7일이면 11-23 이지만 원본 값 그대로)
        $imp('IMP-2', 6000, '2026-11-17 10:00:00', '2026-11-22', 3);    // 내일 → 노란 상자
        $imp('IMP-3', 4000, '2026-11-20 10:00:00', '2026-11-27', 1);
        $this->order('NEW-1', 5000, 'pos_card', '2026-11-10 10:00:00');  // 새 시스템 주문 = 주문일 + 7일 = 11-17 → 대상

        $svc = app(\App\Services\SettlementService::class);
        $this->assertSame(15000, $svc->pendingByVendor()->first()['gross']);
        $nd = $svc->notDueByVendor()->first();
        $this->assertSame([4, 2, 10000, '2026-11-22'], [$nd['count'], $nd['orders'], $nd['amount'], $nd['first_due']]);

        $this->actingAs($this->admin)->post(route('admin.settlements.oneshot', $this->vendor))->assertRedirect();
        $this->assertSame(15000, Settlement::firstOrFail()->gross_amount);
        $this->assertEqualsCanonicalizing(['IMP-2', 'IMP-3'], Order::where('status', 5)->pluck('order_no')->all());
        // 기간 정산(자동 정산 경로)은 옮겨 온 주문을 여전히 빼고 정산하지 않는다
        $this->assertTrue($svc->generate(\Illuminate\Support\Carbon::parse('2026-11-01'), \Illuminate\Support\Carbon::parse('2026-11-30'))->isEmpty());
    }

    /** 원본 #6: 승인일 d 는 d 를 포함해 d+10일 이후에 조회한 기록이 있어야 확정 → 미확정 첫 날 경고 */
    public function test_late_payletter_rows_need_confirmed_query(): void
    {
        $pg = app(PgSettlementService::class);
        $load = fn (string $f, string $t, string $at) => DB::table('settle_pg_loads')->insert(['vendor_id' => $this->vendor->id, 'label' => 'q', 'approved_from' => $f, 'approved_to' => $t,
            'queried_from' => $f, 'queried_to' => $t, 'created_at' => $at, 'updated_at' => $at]);
        $load('2026-06-01', '2026-11-20', '2026-11-21 01:09:00');
        $load('2026-11-06', '2026-11-20', '2026-11-21 09:09:00');

        $this->assertSame('2026-11-12', $pg->unfinalFrom($this->vendor, '2026-11-06', '2026-11-16'));   // 11-12 + 10 = 11-22 > 조회일 11-21
        $this->assertSame('', $pg->unfinalFrom($this->vendor, '2026-06-09', '2026-11-05'));             // 완료된 옛 묶음은 모두 확정
        $this->assertSame('2026-11-21', $pg->unfinalFrom($this->vendor, '2026-11-21', '2026-11-21'));   // 조회 안 한 날

        $this->pg('2026-11-10', 263080);
        $c = $pg->cardSettle($this->vendor, '2026-11-06', '2026-11-16');
        $this->assertTrue($c['short']);
        $this->assertSame('2026-11-12', $c['unfinal']);
        $this->assertSame(238482, $c['pay']);                                      // 실서버 확인값: 카드 263,080 → 238,482

        \App\Models\Setting::put(['settle_due_days' => 5]);                       // 대상 주문일 11-06~11-16 (원본 5일 기준 확인값)
        $this->order('A-1', 263080, 'pos_card', '2026-11-06 10:00:00');
        $this->order('A-2', 1000, 'pos_card', '2026-11-16 10:00:00');
        $this->actingAs($this->admin)->get(route('admin.settlements.index', ['all' => 1]))->assertOk()
            ->assertSee('2026-11-12 이후 카드 결제가 덜 반영됐을 수 있음 → [보고서]로 대사');

        // 12-01 에 다시 조회하면 모두 확정
        $load('2026-11-06', '2026-11-30', '2026-12-01 09:00:00');
        $this->assertSame('', $pg->unfinalFrom($this->vendor, '2026-11-06', '2026-11-16'));
    }

    /** 원본 #5·#6: 원샷 [보고서]로 열면 수동 불러오기 칸 없이 미확정 첫 날 ~ 끝을 자동 대사 */
    public function test_report_opened_from_oneshot_auto_reconciles(): void
    {
        DB::table('settle_pg_loads')->insert(['vendor_id' => $this->vendor->id, 'label' => 'q', 'approved_from' => '2026-11-01', 'approved_to' => '2026-11-20',
            'queried_from' => '2026-11-01', 'queried_to' => '2026-11-20', 'created_at' => '2026-11-21 01:00:00', 'updated_at' => '2026-11-21 01:00:00']);
        $this->pg('2026-11-08', 5000);
        $url = fn (array $q = []) => route('admin.settlements.report', ['vendor' => $this->vendor->id, 'from' => '2026-11-06', 'to' => '2026-11-16', 'src' => 'pending'] + $q);

        $this->actingAs($this->admin)->get($url())->assertOk()
            ->assertSee('"from":"2026-11-12","to":"2026-11-16"', false)               // 자동 대사 범위 = 미확정 첫 날 ~ 끝
            ->assertSee('카드 결제 내역을 맞추는 중')->assertDontSee('id="plGo"', false)->assertDontSee('저장 일시');
        $this->get($url(['synced' => 1]))->assertOk()->assertSee('✓ 카드 결제 대사 완료')->assertSee('const SR_SYNC = null', false);
        $this->get($url(['synced' => 1, 'syncerr' => 2]))->assertOk()->assertSee('✕ 카드 결제 대사 일부 실패 (2일)')->assertSee('다시 맞추기');
        // 완료된 옛 묶음(모두 확정)은 조회 없이 바로 완료
        $this->get(route('admin.settlements.report', ['vendor' => $this->vendor->id, 'from' => '2026-11-01', 'to' => '2026-11-05', 'src' => 'done']))
            ->assertOk()->assertSee('const SR_SYNC = null', false)->assertSee('✓ 카드 결제 대사 완료');
        // 기간 없이 열면 예전처럼 수동 불러오기·기록 표
        $this->get(route('admin.settlements.report', ['vendor' => $this->vendor->id]))->assertOk()->assertSee('id="plGo"', false)->assertSee('저장 일시');
        // 조회 키가 없으면 안내
        config(['siren.payletter' => ['url' => '', 'clients' => []]]);
        $this->get($url())->assertOk()->assertSee('페이레터 조회 키 설정이 없어')->assertSee('const SR_SYNC = null', false);
    }

    /** 원본 #7 보안: 원샷 엑셀이 로그인 없이 계좌·정산금액을 내려줬음 → 이관 앱의 정산 엑셀·보고서·불러오기는 운영사만 */
    public function test_settlement_exports_and_loads_require_super_admin(): void
    {
        $vendorUser = User::factory()->create(['role' => 'vendor', 'vendor_id' => $this->vendor->id]);
        $gets = [route('admin.settlements.index'), route('admin.settlements.tax48'), route('admin.settlements.tax48.export'), route('admin.settlements.tax48.hometax'), route('admin.settlements.oneshot.export'), route('admin.settlements.report', ['vendor' => $this->vendor->id]),
            route('admin.settlements.report.export', ['vendor' => $this->vendor->id])];

        foreach ($gets as $u) {
            $this->get($u)->assertRedirect(route('login'));
        }
        $this->post(route('admin.settlements.oneshot', $this->vendor))->assertRedirect(route('login'));
        $this->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $this->vendor->id, 'date' => '2026-11-12'])->assertUnauthorized();
        $this->deleteJson(route('admin.settlements.pg-load.destroy', [$this->vendor, 1]))->assertUnauthorized();

        $this->actingAs($vendorUser);
        foreach ($gets as $u) {
            $this->get($u)->assertForbidden();
        }
        $this->post(route('admin.settlements.oneshot', $this->vendor))->assertForbidden();
        $this->postJson(route('admin.settlements.pg-load'), ['vendor_id' => $this->vendor->id, 'date' => '2026-11-12'])->assertForbidden();
        $this->deleteJson(route('admin.settlements.pg-load.destroy', [$this->vendor, 1]))->assertForbidden();
        $this->assertSame(0, Settlement::count());
    }

    /** 원본 2026-11-26·12-03: 기간 없이 열면 첫 정산분(지난 정산 다음 날 ~ 11-20) 한 줄 + 토~금 한 주에 한 줄, 가장 오래된 줄만 정산 */
    public function test_oneshot_weekly_rows(): void
    {
        $svc = app(\App\Services\SettlementService::class);
        $this->assertSame('2026-11-20', $svc::weeklyCutoff(\Illuminate\Support\Carbon::parse('2026-11-30')));
        $this->assertSame('2026-11-27', $svc::weeklyCutoff(\Illuminate\Support\Carbon::parse('2026-12-07')));
        $this->assertSame('2026-11-27', $svc::weeklyCutoff(\Illuminate\Support\Carbon::parse('2026-12-13')));   // 일요일도 그 주
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-14 09:00:00'));                                // → 12-04(금)까지

        $this->order('DONE', 1000, 'pos_card', '2026-11-05 10:00:00', 6);
        $this->order('OLD', 1500, 'pos_card', '2026-11-03 10:00:00');          // 지난 정산보다 오래됨 → 따로 알림
        $this->order('F1', 2000, 'pos_card', '2026-11-06 00:00:00');
        $this->order('F2', 3000, 'pos_card', '2026-11-20 23:59:59');           // 금요일 밤 = 첫 정산분
        $this->order('W1', 4000, 'pos_card', '2026-11-21 00:00:00');           // 토요일 = 다음 줄
        $this->order('W2', 5000, 'pos_card', '2026-11-27 12:00:00');
        $this->order('W3', 6000, 'pos_card', '2026-12-04 12:00:00');
        $this->order('LATER', 7000, 'pos_card', '2026-12-05 00:00:00');        // 아직 정산일 전
        $this->pg('2026-11-10', 2000);
        $this->pg('2026-11-24', 4000);

        ['rows' => $rows, 'old' => $old] = $svc->pendingByWeek();
        $this->assertSame([['2026-11-06', '2026-11-20', 5000, true], ['2026-11-21', '2026-11-27', 9000, false], ['2026-11-28', '2026-12-04', 6000, false]],
            $rows->map(fn ($r) => [$r['start'], $r['end'], $r['gross'], $r['is_first']])->all());
        $this->assertSame([1500, '2026-11-05'], [$old[0]['gross'], $old[0]['before']]);

        // 카드 승인일 기간은 줄끼리 이어진다 (겹침·빈틈 없음)
        $html = $this->actingAs($this->admin)->get(route('admin.settlements.index'))->assertOk()
            ->assertSee('지난 정산보다 오래된 미정산 주문')->assertSee('앞 기간을')
            ->assertSee('국세청 신고자료')->getContent();
        $this->assertSame(1, substr_count($html, '>정산완료</button>'));
        foreach (['2026-11-06 ~ 2026-11-20', '2026-11-21 ~ 2026-11-27', '2026-11-28 ~ 2026-12-04'] as $w) {
            $this->assertStringContainsString('승인일 <span class="num">'.$w, $html);
        }
        $this->get(route('admin.settlements.index', ['all' => 1]))->assertOk()->assertSee('누적 전체를 한 줄로');
        $this->get(route('admin.settlements.index', ['e_date' => '2026-11-05', 'vendor' => $this->vendor->id]))->assertOk()->assertSee('1,500');
        $this->assertSame(0, $svc->pendingByVendor(null, null, 99999)->count());

        // 줄의 기간을 그대로 싣고 정산 → 그 기간 주문만. 남은 줄의 시작은 그대로 이어진다
        $this->post(route('admin.settlements.oneshot', $this->vendor), ['s_date' => '2026-11-06', 'e_date' => '2026-11-20'])->assertRedirect();
        $this->assertEqualsCanonicalizing(['OLD', 'W1', 'W2', 'W3', 'LATER'], Order::where('status', 5)->pluck('order_no')->all());
        $next = $svc->pendingByWeek();
        $this->assertSame(['2026-11-21', '2026-11-27', true], [$next['rows'][0]['start'], $next['rows'][0]['end'], $next['rows'][0]['is_first']]);
    }

    /** 정산 이력이 없는 업체: 시작일 없이 11-20 까지 전부 한 줄, 화면에는 첫 카드 승인일부터 */
    public function test_weekly_first_bundle_without_history(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03 09:00:00'));
        $this->order('A', 2000, 'pos_card', '2026-10-10 10:00:00');
        $this->order('B', 3000, 'pos_card', '2026-11-19 10:00:00');
        $this->pg('2026-10-08', 2000);
        $r = app(\App\Services\SettlementService::class)->pendingByWeek()['rows'];
        $this->assertSame([[null, '2026-11-20', 5000]], $r->map(fn ($x) => [$x['start'], $x['end'], $x['gross']])->all());
        $this->actingAs($this->admin)->get(route('admin.settlements.index'))->assertOk()->assertSee('2026-10-08 ~ 2026-11-20');
    }

    /** 원본 e7a843d2: 현금·계좌이체로 입력된 주문 ↔ 주문 없이 남은 카드 승인 (라~바), 승인 없는 카드 주문 ↔ 이틀 차이 (사), 승인 없음 빼기 */
    public function test_report_links_cash_entered_orders_to_card_approvals(): void
    {
        $this->order('CA-1', 5000, 'pos_cash', '2026-11-10 16:30:00', 5);                     // (라) 같은 날 같은 금액, 가까운 시각
        $this->order('CA-2', 3000, 'pos_cash', '2026-11-10 16:00:00', 5);                     // (마) 같은 날 현금 2건 합 = 승인 1건
        $this->order('CA-3', 4000, 'pos_cash', '2026-11-10 16:05:00', 5);
        $this->order('CA-4', 2500, 'pos_transfer', '2026-11-10 18:00:00', 5);                 // (바) 다음 날 같은 금액
        $this->order('CA-5', 1200, 'pos_cash', '2026-11-10 19:00:00', 5);                     // 맞는 승인 없음 → 현금 그대로
        $this->order('C2-1', 7700, 'pos_card', '2026-11-10 12:00:00', 5);                     // (사) 이틀 뒤 승인
        $this->order('NP-1', 9900, 'pos_card', '2026-11-10 13:00:00', 5);                     // 승인 없음 (EIS 에는 있음)
        $this->order('NP-2', 1100, 'pos_card', '2026-11-14 13:00:00', 5);                     // 그날 줄이 이것뿐 → 소계도 빠짐
        $this->pg('2026-11-10', 5000, true, '', '', '2026-11-10 09:00:00');
        $this->pg('2026-11-10', 5000, true, '', '', '2026-11-10 16:42:00');
        $this->pg('2026-11-10', 7000, true, '', '', '2026-11-10 16:09:00');
        $this->pg('2026-11-11', 2500, true, '', '', '2026-11-11 10:00:00');
        $this->pg('2026-11-12', 7700, true, '', '', '2026-11-12 10:00:00');
        $this->pg('2026-11-14', 300, true, '', '', '2026-11-14 10:00:00');                    // 11-14 소계는 페이레터 줄 때문에 남는다 → 다른 날로 확인

        $P = fn ($rows) => SettlementReport::plain($rows);
        $r = app(SettlementReport::class)->build($this->vendor, '2026-11-10', '2026-11-14', 8.5)['report'];
        $rows = $P($r['rows']);
        $row = fn ($no) => array_values(array_filter($rows, fn ($x) => strtok((string) $x[3], "\n") === $no))[0] ?? null;
        $this->assertSame(['카드', '5,000 (현금 입력, 16:42 카드 결제)'], [$row('CA-1')[1], $row('CA-1')[6]]);
        $this->assertSame(['카드', '7,000 (현금 입력 2건, 16:09 카드 결제)'], [$row('CA-2')[1], $row('CA-2')[6]]);
        $this->assertSame('합쳐 결제 (16:00 줄에 포함)', $row('CA-3')[6]);
        $this->assertSame(['카드', '2,500 (계좌이체 입력, 11-11 카드 결제)'], [$row('CA-4')[1], $row('CA-4')[6]]);
        $this->assertSame(['현금', '-'], [$row('CA-5')[1], $row('CA-5')[6]]);
        $this->assertSame('7,700 (11-12 결제)', $row('C2-1')[6]);
        $this->assertNull($row('NP-1'));
        $this->assertNull($row('NP-2'));
        $pos = array_values(array_filter($rows, fn ($x) => $x[4] === 'POS에 없음'));
        $this->assertSame([5000, 300], array_column($pos, 6));                                   // 09:00 5,000 승인만 주문 없이 남는다

        $chk = $P($r['chk']);
        $this->assertSame(['2건', 11000], array_slice($chk[0], 1, 2));                           // 승인 없음 NP-1·NP-2
        $this->assertStringContainsString('이틀 차이 1건', $chk[2][3]);
        $this->assertSame(['4건', 14500], array_slice($chk[3], 1, 2));                           // CA-1 + CA-2·3 + CA-4
        $this->assertStringContainsString('카드 승인이 없어 내역에서 뺀 주문 2건 11,000원은 EIS 매출에만', $chk[4][3]);

        $sm = array_column($P($r['sm']), null, 0);
        $this->assertSame(['카드 승인', 7, 22200, 0, 22200, 27500], $sm['카드 승인']);         // 주문 5건(현금 입력 4 + C2-1) + POS에 없는 승인 2줄, 승인 없음 2건은 빠짐
        $this->assertSame(['현금', 1, 1200, 0, 1200, '-'], $sm['현금']);
        $this->assertSame(['EIS 매출 (수령완료·정산완료 주문)', 8, 34400, '', '', ''], $sm['EIS 매출 (수령완료·정산완료 주문)']);
        $this->assertSame(27500, $r['card']);                                                     // 정산금 기준(페이레터 합계)은 그대로
        $this->assertSame($r['pay'], app(SettlementReport::class)->build($this->vendor, '2026-11-10', '2026-11-14', 8.5, '', true)['report']['pay']);

        // 11-13 에는 주문도 승인도 없고, 11-14 는 POS에 없는 300원 줄 때문에 소계가 남는다. 승인 없음 주문만 있는 날은 소계가 없다
        $r2 = app(SettlementReport::class)->build($this->vendor, '2026-11-14', '2026-11-14', 8.5)['report'];
        $this->assertSame(['2026-11-14 소계'], array_values(array_filter(array_column($P($r2['rows']), 0), fn ($v) => str_ends_with((string) $v, '소계'))));
        DB::table('settle_pg_rows')->where('amount', 300)->delete();
        $r3 = app(SettlementReport::class)->build($this->vendor, '2026-11-14', '2026-11-14', 8.5)['report'];
        $this->assertSame([], $r3['rows']);
    }

    /** 원본 82cb204f: 국세청 신고자료(별지 제48호) — 막는 사유, 월별 집계, 엑셀 */
    public function test_tax48_report(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-05 09:00:00'));
        $tax = app(\App\Services\Tax48Report::class);
        $this->order('C1', 1000, 'pos_card', '2026-10-02 10:00:00');
        $this->pg('2026-09-30', 9999);                                         // 앞 분기
        $this->pg('2026-10-02', 1000);
        $this->pg('2026-10-03', 5000);
        $this->pg('2026-10-03', -5000);                                        // 취소는 원 결제월에서 뺀다
        $this->pg('2026-12-31', 7000);
        $msgs = fn ($t) => implode(' | ', array_column($t['block'], 'msg'));

        $t = $tax->build(2026, 4);
        $this->assertFalse($t['ok']);
        $this->assertStringContainsString('2026-10-01 부터 확정되지 않았어요', $msgs($t));
        $this->assertStringContainsString('2027-01-10 이후에', $msgs($t));
        $this->assertStringContainsString('대표자 성명이 없어요', $msgs($t));
        $this->assertStringContainsString('둘 중 하나는', $msgs($t));
        $this->assertStringContainsString('아직 끝나지 않은 분기', $msgs($tax->build(2027, 1)));
        $this->actingAs($this->admin)->get(route('admin.settlements.tax48'))->assertOk()->assertSee('2026년 제4분기')->assertSee('아직 신고자료를 만들 수 없어요');
        $this->get(route('admin.settlements.tax48.export'))->assertRedirect();  // 막힌 상태에서는 주소로 직접 열어도 안 내려준다

        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-11 09:00:00'));
        DB::table('settle_pg_loads')->insert(['vendor_id' => $this->vendor->id, 'label' => 'q', 'queried_from' => '2026-10-01', 'queried_to' => '2026-12-31', 'created_at' => '2027-01-11 08:00:00', 'updated_at' => now()]);
        $this->vendor->update(['representative' => '홍길동', 'representative_birth' => '19800131', 'contact_phone' => '010-0000-0000']);
        $t = $tax->build(2026, 4);
        $this->assertTrue($t['ok'], $msgs($t));
        // 원본 d0cc5e93: 건수는 결제·취소 각 1건 (10월 = 1000 승인 + 5000 승인 + 5000 취소 = 3건), 금액은 승인 − 취소
        $this->assertSame([['202610', 3, 1000], ['202612', 1, 7000]], array_map(fn ($r) => [$r['ym'], $r['n'], $r['amt']], $t['rows']));
        $this->assertSame([[$this->vendor->name, '202610', 'terminal', '', 2, 1, 1000], [$this->vendor->name, '202612', 'terminal', '', 1, 0, 7000]],   // 결제수단별 확인 표
            array_map(fn ($m) => [$m['who'], $m['ym'], $m['kind'], $m['method'], $m['n_ok'], $m['n_cc'], $m['amt']], $t['methods']));
        $this->assertSame(['', '19800131', '', '010-0000-0000'], [$t['rows'][0]['biz'], $t['rows'][0]['birth'], $t['rows'][0]['tel'], $t['rows'][0]['hp']]);
        $this->assertCount(2, $t['warn']);                                     // 사업자번호 없음 · 송금 전 주문
        $this->vendor->update(['business_no' => '1234567890']);
        $this->assertSame('123-45-67890', $tax->build(2026, 4)['rows'][0]['biz']);

        $this->get(route('admin.settlements.tax48'))->assertOk()->assertSee('신고자료를 만들 수 있어요')->assertSee('결제수단별 내역')->assertSee('(값 없음)');
        $bin = $this->get(route('admin.settlements.tax48.export'))->assertOk()->getContent();
        $sheets = $this->sheets($bin);
        // 원본 34b345eb: 세무사 양식 파일에 값만 채운다 — 서식 번호·병합·작성방법은 양식 그대로, 파란 예시 줄은 지운다
        $this->assertStringContainsString('<c r="D25" s="10"><f>SUM(D10:D24)</f><v>4</v></c><c r="E25" s="10"><f>SUM(E10:E24)</f><v>8000</v></c>', $sheets[0]);
        $this->assertStringContainsString('<c r="B10" s="5" t="inlineStr"><is><t xml:space="preserve">202610</t>', $sheets[0]);
        $this->assertStringContainsString('<c r="E11" s="9"><v>7000</v></c>', $sheets[0]);
        $this->assertStringContainsString('<c r="A12" s="5"/>', $sheets[0]);       // 빈 줄도 테두리 서식은 남는다
        $this->assertStringContainsString('<mergeCell ref="F8:M8"/>', $sheets[0]);
        $this->assertStringContainsString('2026년 제4분기', $sheets[0]);
        $this->assertStringContainsString('합계 행은 편의상', $sheets[0]);
        $this->assertStringNotContainsString('seller01', $sheets[0]);                // 양식의 예시 줄
        $this->assertStringNotContainsString('15400000', $sheets[0]);
        $this->assertSame(1, substr_count($sheets[0], '<row r="10"'));

        // 원본 bc3e66e3: 홈택스 제출용 엑셀 — 1행 제목, A열 RD, 24열, 판매자·월·구분코드별 한 줄
        $home = route('admin.settlements.tax48.hometax', ['y' => 2026, 'q' => 4]);
        $res = $this->get($home)->assertOk();
        $biz = preg_replace('/\D/', '', \App\Models\Setting::site()['company_reg_no']);
        $this->assertStringContainsString("A_{$biz}_20264_1.xlsx", $res->headers->get('Content-Disposition'));
        $x = $this->sheets($res->getContent())[0];
        $this->assertStringContainsString('<t xml:space="preserve">레코드 구분</t>', $x);
        $this->assertSame(3, substr_count($x, '<row '));                                         // 제목 + 10월 + 12월
        $this->assertMatchesRegularExpression('/<c r="A2" t="inlineStr"><is><t xml:space="preserve">RD<\/t>.*<c r="F2"><v>1234567890<\/v><\/c>.*<c r="J2"><v>202610<\/v><\/c>.*<c r="L2"><v>3<\/v><\/c>.*<c r="R2"><v>1000<\/v><\/c>.*<c r="X2" t="inlineStr"><is><t xml:space="preserve">C<\/t>/s', $x);
        $this->assertStringNotContainsString('<c r="G2"', $x);                                 // 사업자번호가 있으면 주민번호 칸은 공란

        $this->pg('2026-11-05', 2000, false);                                                    // 온라인 결제, 결제수단 값 없음 → 사람이 골라야
        $this->get($home)->assertRedirect()->assertSessionHasErrors('hometax');
        $this->get(route('admin.settlements.tax48', ['y' => 2026, 'q' => 4]))->assertSee('홈택스 제출용 엑셀 내려받기')->assertSee('name="code[online|]"', false);
        $x = $this->sheets($this->get($home.'&code[online|]=T')->assertOk()->getContent())[0];
        $this->assertSame(4, substr_count($x, '<row '));
        $this->assertMatchesRegularExpression('/<c r="J3"><v>202611<\/v><\/c>.*<c r="X3" t="inlineStr"><is><t xml:space="preserve">T<\/t>/s', $x);
        $this->assertSame(['C', 'T', ''], [\App\Services\Tax48Report::defCode('online', 'NaverPayCard'), \App\Services\Tax48Report::defCode('online', 'kakaopay'), \App\Services\Tax48Report::defCode('online', 'banktransfer')]);

        // 16번째 줄부터 (을)
        $t['rows'] = array_map(fn ($i) => ['seq' => $i, 'n' => 1, 'amt' => 10] + $t['rows'][0], range(1, 31));
        $sheets = $this->sheets($tax->xlsx($t));
        $this->assertStringContainsString('<c r="A24" s="5"><v>15</v></c>', $sheets[0]);
        $this->assertStringContainsString('<c r="A9" s="5"><v>16</v></c>', $sheets[1]);
        $this->assertStringContainsString('<c r="E25" s="10"><f>SUM(E9:E24)</f><v>160</v></c>', $sheets[1]);   // 14줄을 넘으면 합계가 내려간다
        $this->assertStringContainsString('<mergeCell ref="A25:C25"/>', $sheets[1]);                 // 합계·작성방법 병합도 같이 내려간다
        $this->assertStringContainsString('<mergeCell ref="A29:M29"/>', $sheets[1]);
        $this->assertStringContainsString('<dimension ref="A1:M29"/>', $sheets[1]);
        $this->assertSame(1, substr_count($sheets[1], '<row r="25"'));
    }

    /** 원본 2bc3f38f: 정산 보고서 메일 — 본문 보고서 + 엑셀 첨부, 주소 검사, 발송 기록, 운영사만 */
    public function test_report_mail(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'admin@site.test']);
        $this->vendor->update(['contact_email' => 'owner@shop.test']);
        $this->order('C1', 5000, 'pos_card', '2026-11-10 10:00:00');
        $this->pg('2026-11-10', 5000, true, '', '', '2026-11-10 10:00:10');
        $url = route('admin.settlements.report.mail');
        $data = ['vendor' => $this->vendor->id, 'rate' => 8.5, 'from' => '2026-11-01', 'to' => '2026-11-15', 'mail_to' => 'a@x.test, b@x.test', 'subject' => "보고서\r\nBcc: z@x.test", 'memo' => '<b>안녕</b>'];
        $this->post($url, $data)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => 'vendor', 'vendor_id' => $this->vendor->id]))->post($url, $data)->assertForbidden();

        $this->actingAs($this->admin);
        $this->get(route('admin.settlements.report', ['vendor' => $this->vendor->id, 'from' => '2026-11-01', 'to' => '2026-11-15']))->assertOk()->assertSee('owner@shop.test')->assertSee('메일 발송');
        foreach ([['mail_to' => ''], ['mail_to' => 'nope'], ['mail_to' => 'a@x.test,b@x.test,c@x.test,d@x.test,e@x.test,f@x.test'], ['subject' => ' '], ['from' => '']] as $bad) {
            $this->post($url, $bad + $data)->assertSessionHasErrors('mail');
        }
        config(['mail.default' => 'log']);
        $this->post($url, $data)->assertSessionHasErrors('mail');                // 기록만 하는 설정이면 보냈다고 하지 않는다
        config(['mail.default' => 'array']);
        $box = fn () => app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(0, $box());

        $this->post($url, $data)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertCount(2, $box());
        $m = $box()[0]->getOriginalMessage();
        $this->assertSame(['a@x.test'], array_map(fn ($a) => $a->getAddress(), $m->getTo()));
        $this->assertSame('보고서 Bcc: z@x.test', $m->getSubject());
        $this->assertSame('admin@site.test', $m->getFrom()[0]->getAddress());
        $body = html_entity_decode($m->getHtmlBody());
        $this->assertStringContainsString('도봉빵 정산 보고서', $body);
        $this->assertStringContainsString('결제·정산 내역', $body);
        $this->assertStringContainsString('&lt;b&gt;', $m->getHtmlBody());          // 전할 말의 태그는 글자로
        $this->assertMatchesRegularExpression('/<th style="[^"]*#f3f4f6/', $m->getHtmlBody());
        $this->assertSame('정산보고서_도봉빵_2026-11-01_2026-11-15.xlsx', $m->getAttachments()[0]->getFilename());
        $this->assertSame('PK', substr($m->getAttachments()[0]->getBody(), 0, 2));
        $log = DB::table('settle_mail_logs')->get();
        $this->assertCount(1, $log);
        $this->assertSame(['a@x.test, b@x.test', 1], [$log[0]->mail_to, (int) $log[0]->ok]);
        $this->get(route('admin.settlements.report', ['vendor' => $this->vendor->id]))->assertOk()->assertSee('최근 발송');

        // 보내다 오류가 나면 실패로 기록하고 알린다
        \Illuminate\Support\Facades\Mail::shouldReceive('html')->andThrow(new \RuntimeException('smtp down'));
        $this->post($url, $data)->assertSessionHasErrors('mail');
        $this->assertSame(0, (int) DB::table('settle_mail_logs')->orderByDesc('id')->value('ok'));
    }

    private function sheets(string $bin): array
    {
        $f = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($f, $bin);
        $z = new \ZipArchive;
        $z->open($f);
        $out = [$z->getFromName('xl/worksheets/sheet1.xml'), $z->getFromName('xl/worksheets/sheet2.xml')];
        $z->close();
        unlink($f);
        $this->assertNotFalse($out[0]);
        foreach (array_filter($out) as $x) {   // 홈택스 제출용은 시트 1개
            $this->assertNotFalse(simplexml_load_string($x));
        }

        return $out;
    }
}

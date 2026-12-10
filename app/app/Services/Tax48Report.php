<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 국세청 신고자료 — 부가가치세법 시행규칙 별지 제48호 「월별 거래 명세(판매대행자료)」. 조회 전용
 *  (원본 다담다 admin/inc_settle_pg.php sp_tax48_build · openmarket_tax48.php, 82cb204f 2026-12-03)
 *
 *  범위: 페이레터 카드 결제(settle_pg_rows)만, 결제구분코드 C. 매장이 직접 받은 현금·이체는 넣지 않는다.
 *  기준월 = 카드 승인일이 속한 달(취소 줄의 승인일은 원 결제일이라 원래 결제한 달에서 빠진다).
 *  건수 = 승인 줄 + 취소 줄 (원본 d0cc5e93, 국세청 판매대행자료 제출양식 12번: 결제 후 취소 = 결제·취소 각 1건), 금액 = 승인 − 취소 (부가세 포함).
 *  신고 가능 = block 이 비어 있음: ① 분기 종료 ② 제출자 정보 ③ 업체마다 분기 모든 날 카드 확정 ④ 업체 대표자·(사업자번호 또는 생년월일)
 */
class Tax48Report
{
    /** 세무사 양식의 명세 줄 수: (갑) 10~24행, (을) 9~22행 */
    public const GAP_ROWS = 15;

    public const EUL_ROWS = 14;

    public function __construct(private PgSettlementService $pg) {}

    /** @return array{ok:bool, y:int, q:int, from:string, to:string, title:string, me:array, rows:array, block:array, warn:array, methods:array, sellers:array, sum_n:int, sum_amt:int} */
    public function build(int $y, int $q): array
    {
        $start = Carbon::create($y, ($q - 1) * 3 + 1, 1)->startOfDay();
        $end = $start->copy()->endOfQuarter();
        [$from, $to, $today] = [$start->toDateString(), $end->toDateString(), now()->toDateString()];
        $site = Setting::site();
        $me = ['company' => trim($site['company_name']), 'biz' => self::bizNo($site['company_reg_no']), 'name' => trim($site['company_ceo'])];
        $rows = $block = $warn = $sellers = [];

        if ($today <= $to) {
            $block[] = ['who' => '', 'msg' => "아직 끝나지 않은 분기예요({$to} 까지). 분기가 끝난 뒤에 만들 수 있어요."];
        }
        if (in_array('', $me, true)) {
            $block[] = ['who' => '', 'msg' => '제출자(운영사) 상호·사업자등록번호·대표자 중 빠진 것이 있어요 — 설정의 사업자 정보에 입력하세요.'];
        }

        // 업체 · 승인월별 카드 결제
        $agg = [];
        foreach (DB::table('settle_pg_rows')->whereDate('approved_on', '>=', $from)->whereDate('approved_on', '<=', $to)->get(['vendor_id', 'approved_on', 'amount']) as $r) {
            $ym = str_replace('-', '', substr((string) $r->approved_on, 0, 7));
            $agg[$r->vendor_id][$ym] ??= ['n' => 0, 'amt' => 0];
            $agg[$r->vendor_id][$ym]['n']++;   // 결제·취소를 각 1건 (2026-12-04 전에는 승인 − 취소)
            $agg[$r->vendor_id][$ym]['amt'] += (int) $r->amount;
        }
        // 카드 주문이 있는데 카드 내역을 한 번도 안 불러온 업체가 조용히 빠지지 않게
        $ids = array_keys($agg);
        $sales = DB::table('orders')->join('stores', 'stores.id', '=', 'orders.store_id')->whereNotNull('stores.vendor_id')
            ->whereIn('orders.status', [2, 3, 4, 5, 6])->whereBetween('orders.created_at', [$start, $end])   // 결제완료 ~ 정산완료
            ->distinct()->get(['stores.vendor_id', 'orders.pay_method']);
        foreach ($sales as $s) {
            if (SettlementReport::classify((string) $s->pay_method)[0] === 'pg') {
                $ids[] = $s->vendor_id;
            }
        }

        foreach (Vendor::whereIn('id', array_unique($ids))->orderBy('id')->get() as $v) {
            $who = $v->name;
            $unf = $this->pg->unfinalFrom($v, $from, $to);
            if ($unf !== '' && $today > $to) {
                $need = $end->copy()->addDays(PgSettlementService::PL_LAG)->toDateString();
                $msg = "카드 결제 내역이 {$unf} 부터 확정되지 않았어요 — 정산 보고서에서 {$unf} ~ {$to} 를 다시 불러오세요.";
                if ($today < $need) {
                    $msg .= " (늦게 잡히는 결제 때문에 {$need} 이후에 불러와야 분기 말일까지 확정돼요)";
                }
                $block[] = ['who' => $who, 'msg' => $msg, 'vendor' => $v->id, 'from' => $unf, 'to' => $to];
            }

            $p = $this->seller($v);
            $sellers[$v->id] = $p;   // 홈택스 제출용 엑셀(결제수단별 줄)이 판매자 인적사항을 쓴다
            if ($p['name'] === '') {
                $block[] = ['who' => $who, 'msg' => '대표자 성명이 없어요 — 업체 정보에 입력하세요.'];
            }
            if ($p['biz'] === '' && $p['birth'] === '') {
                $block[] = ['who' => $who, 'msg' => '사업자등록번호도 대표자 생년월일도 없어요 — 둘 중 하나는 있어야 해요.'];
            } elseif ($p['biz'] === '') {
                $warn[] = ['who' => $who, 'msg' => '사업자등록번호가 없어 개인(빈칸)으로 적혀요. 사업자라면 업체 정보에 번호를 입력하세요.'];
            }
            $wait = Order::whereHas('store', fn ($s) => $s->where('vendor_id', $v->id))->where('status', OrderStatus::PickedUp->value)
                ->whereBetween('created_at', [$start, $end])->count();
            if ($wait > 0) {
                $warn[] = ['who' => $who, 'msg' => '이 분기 주문 중 원샷 정산(송금) 전인 주문이 '.number_format($wait).'건 있어요. 신고 금액은 카드 승인 기준이라 그대로 포함돼요.'];
            }

            $months = $agg[$v->id] ?? [];
            ksort($months);
            foreach ($months as $ym => $a) {
                $n = $a['n'];
                if ($a['amt'] < 0) {
                    $block[] = ['who' => $who, 'msg' => $ym.' 카드 합계가 음수('.number_format($a['amt']).'원)예요 — 정산 보고서에서 결제 내역을 확인하세요.'];

                    continue;
                }
                if ($a['amt'] === 0 && $n === 0) {
                    continue;
                }
                $rows[] = ['seq' => count($rows) + 1, 'ym' => (string) $ym, 'code' => 'C', 'n' => $n, 'amt' => $a['amt']] + $p;
            }
        }
        // 결제수단별 내역(확인용, 엑셀에는 넣지 않음) — 제출양식은 금액을 결제수단 구분코드(C 신용카드 / T 선불 / D 직불 …)별로 나눠 적으므로
        //  페이레터가 준 결제수단 값(pg_code)이 어떤 모양인지 화면에서 본다
        $names = Vendor::pluck('name', 'id');
        $methods = [];
        foreach (DB::table('settle_pg_rows')->whereDate('approved_on', '>=', $from)->whereDate('approved_on', '<=', $to)
            ->orderBy('vendor_id')->orderBy('approved_on')->get(['vendor_id', 'approved_on', 'kind', 'pg_code', 'amount']) as $r) {
            $ym = str_replace('-', '', substr((string) $r->approved_on, 0, 7));
            $k = "{$r->vendor_id}|{$ym}|{$r->kind}|{$r->pg_code}";
            $methods[$k] ??= ['vid' => (int) $r->vendor_id, 'who' => (string) ($names[$r->vendor_id] ?? $r->vendor_id), 'ym' => $ym, 'kind' => (string) $r->kind, 'method' => (string) $r->pg_code,
                'key' => "{$r->kind}|{$r->pg_code}", 'code' => self::defCode((string) $r->kind, (string) $r->pg_code), 'n_ok' => 0, 'n_cc' => 0, 'amt' => 0];
            $methods[$k][$r->amount < 0 ? 'n_cc' : 'n_ok']++;
            $methods[$k]['amt'] += (int) $r->amount;
        }
        ksort($methods, SORT_NATURAL);

        if (! $rows && ! $block) {
            $block[] = ['who' => '', 'msg' => '이 분기에 저장된 카드 결제가 없어요.'];
        }

        return ['ok' => ! $block, 'y' => $y, 'q' => $q, 'from' => $from, 'to' => $to,
            'title' => "{$y}년 제{$q}분기 ({$start->month}월 {$start->day}일 ~ {$end->month}월 {$end->day}일)",
            'me' => $me, 'rows' => $rows, 'block' => $block, 'warn' => $warn, 'methods' => array_values($methods), 'sellers' => $sellers,
            'sum_n' => array_sum(array_column($rows, 'n')), 'sum_amt' => array_sum(array_column($rows, 'amt'))];
    }

    /** 의뢰업체 인적사항. 아이디 = 업체 로그인 계정, 관리번호 = 업체 번호. 휴대전화면 휴대전화 칸, 아니면 전화번호 칸 */
    private function seller(Vendor $v): array
    {
        $birth = trim((string) $v->representative_birth);
        $phone = trim((string) $v->contact_phone);
        $mobile = str_starts_with(preg_replace('/\D/', '', $phone), '01');

        return ['company' => (string) $v->name, 'biz' => self::bizNo($v->business_no), 'birth' => preg_match('/^\d{8}$/', $birth) ? $birth : '',
            'name' => trim((string) $v->representative), 'mno' => (string) $v->id,
            'id' => (string) User::where('vendor_id', $v->id)->orderBy('id')->value('email'),
            'tel' => $mobile ? '' : $phone, 'hp' => $mobile ? $phone : '', 'email' => trim((string) $v->contact_email)];
    }

    /** 숫자 10자리면 000-00-00000, 아니면 '' */
    private static function bizNo(?string $v): string
    {
        $d = preg_replace('/\D/', '', (string) $v);

        return strlen($d) === 10 ? substr($d, 0, 3).'-'.substr($d, 3, 2).'-'.substr($d, 5) : '';
    }

    /** 결제구분코드 (국세청 판매대행자료 제출양식 24번) */
    public const CODES = ['C' => 'C 신용카드', 'T' => 'T 선불(머니·포인트)', 'A' => 'A 현금영수증', 'D' => 'D 직불(계좌)', 'N' => 'N 휴대폰소액', 'R' => 'R 기타'];

    /** 결제수단 값으로 고른 기본 구분코드. 단말기·카드·삼성페이 = C, 카카오페이·포인트·머니 = T, 모르는 값은 '' (사람이 고른다) */
    public static function defCode(string $kind, string $method): string
    {
        $m = mb_strtolower($method);
        if ($kind === 'terminal' || $m === 'creditcard' || $m === 'samsungpay' || str_contains($m, 'card') || str_contains($m, '카드')) {
            return 'C';
        }
        if ($m === 'kakaopay' || str_contains($m, 'point') || str_contains($m, 'money') || str_contains($m, '포인트') || str_contains($m, '머니')) {
            return 'T';
        }

        return '';
    }

    /**
     * 홈택스 전산매체제출용 줄 (원본 다담다 bc3e66e3 · 국세청 「판매대행자료 제출양식」 DATA RECORD, 엑셀 예시 A_1234567890_20181_1.xlsx)
     *  판매자·월·구분코드별 한 줄, 건수 = 승인 + 취소, 금액 = 승인 − 취소. 숫자 앞에 0 을 채우지 않는다(예시 파일과 같게).
     *
     * @param  array<string, string>  $codes  '구분|결제수단 값' => 고른 구분코드 (없으면 기본값)
     * @return array{rows: array<int, array<int, int|string>>, name: string, n: int, amt: int}
     *
     * @throws \RuntimeException 고르지 않은 결제수단·빠진 인적사항 등 — 메시지를 화면에 보여 준다
     */
    public function hometax(array $t, array $codes): array
    {
        $groups = $bad = [];
        foreach ($t['methods'] as $m) {
            $code = (string) ($codes[$m['key']] ?? $m['code']);
            if (! isset(self::CODES[$code])) {
                $bad[] = ($m['method'] === '' ? '(값 없음)' : $m['method']).' '.$m['ym'];

                continue;
            }
            $k = "{$m['vid']}|{$m['ym']}|{$code}";
            $groups[$k] ??= ['vid' => $m['vid'], 'who' => $m['who'], 'ym' => $m['ym'], 'code' => $code, 'n' => 0, 'amt' => 0];
            $groups[$k]['n'] += $m['n_ok'] + $m['n_cc'];
            $groups[$k]['amt'] += $m['amt'];
        }
        if ($bad) {
            throw new \RuntimeException('구분코드를 고르지 않은 결제수단이 있어요: '.implode(', ', $bad));
        }
        ksort($groups, SORT_NATURAL);
        $digits = fn ($v) => preg_replace('/\D/', '', (string) $v);
        $numOrText = fn (string $d) => $d !== '' && $d[0] !== '0' ? (int) $d : $d;   // 앞자리가 0 이면 글자로 둔다
        $meBiz = $digits($t['me']['biz']);
        if (strlen($meBiz) !== 10) {
            throw new \RuntimeException('제출자 사업자등록번호가 10자리가 아니에요.');
        }
        $rows = [];
        foreach ($groups as $g) {
            if ($g['n'] === 0 && $g['amt'] === 0) {
                continue;
            }
            $s = $t['sellers'][$g['vid']] ?? throw new \RuntimeException("{$g['who']} 판매자 인적사항이 없어요.");
            [$biz, $birth, $tel, $hp] = [$digits($s['biz']), $digits($s['birth']), $digits($s['tel']), $digits($s['hp'])];
            $indiv = strlen($biz) !== 10;
            if ($indiv && (strlen($birth) !== 8 || $hp === '' || $s['email'] === '')) {
                throw new \RuntimeException("{$g['who']} : 사업자등록번호가 없으면 대표자 생년월일·휴대폰번호·전자우편 주소가 모두 있어야 제출돼요.");
            }
            if (strlen($tel) > 11 || strlen($hp) > 11) {
                throw new \RuntimeException("{$g['who']} : 전화번호는 숫자 11자리까지예요.");
            }
            $neg = $g['amt'] < 0 ? 1 : 0;
            $rows[] = ['RD', $t['y'], $t['q'], $numOrText($meBiz), count($rows) + 1,
                $indiv ? '**********' : $numOrText($biz),
                $indiv ? substr($birth, 2) : '',                 // 사업자번호가 있으면 공란, 없으면 생년월일 6자리
                $s['name'], mb_substr($s['mno'], 0, 12), (int) $g['ym'], '',
                $g['n'], 0, 0, $neg, abs($g['amt']), $neg, abs($g['amt']),
                mb_substr($s['id'], 0, 20), '1', $tel, $hp, mb_substr($s['email'], 0, 40), $g['code']];
        }
        if (! $rows) {
            throw new \RuntimeException('제출할 줄이 없어요.');
        }

        return ['rows' => $rows, 'name' => "A_{$meBiz}_{$t['y']}{$t['q']}_1.xlsx",
            'n' => array_sum(array_column($rows, 11)), 'amt' => array_sum(array_map(fn ($r) => ($r[16] ? -1 : 1) * $r[17], $rows))];
    }

    /** 홈택스 제출용 엑셀: 1행 = 열 제목(홈택스는 2행부터 읽는다), A열 = 'RD', 24열(A~X). 문자 열은 글자 칸 */
    public function hometaxXlsx(array $h): string
    {
        $head = ['레코드 구분', '결제 연도', '분기 구분', '제출자 사업자번호', '일련 번호', '의뢰업체 사업자번호', '의뢰업체 대표자주민번호', '의뢰업체 대표자성명',
            '의뢰업체 관리번호', '판매대행 년월', '결제구분', '판매대행 건수', '봉사료금액 음수표시', '봉사료금액', '봉사료제외금액 음수표시', '봉사료제외금액',
            '판매대행금액 음수표시', '판매대행금액', '의뢰업체 아이디', '의뢰업체 아이디수', '의뢰업체 전화번호', '의뢰업체 휴대폰번호', '의뢰업체 E-Mail주소', '구분 코드'];
        $text = [0, 6, 7, 8, 10, 18, 19, 20, 21, 22, 23];   // 레코드구분·주민번호·성명·관리번호·결제구분·아이디·아이디수·전화·휴대폰·메일·구분코드
        $rows = array_map(function ($r) use ($text) {
            foreach ($text as $i) {
                $r[$i] = (string) $r[$i];
            }

            return $r;
        }, $h['rows']);

        return SimpleXlsx::make(['Sheet1' => [$head, ...$rows]], ['Sheet1' => [8, 6, 6, 13, 6, 13, 16, 12, 10, 10, 9, 9, 11, 11, 15, 14, 13, 14, 12, 9, 13, 13, 24, 6]]);
    }

    /** 세무사가 준 별지 제48호 양식 원본 (원본 다담다 inc_tax48_tpl.php 와 같은 파일, md5 b1077b2fc452448465d9018fdc8c69f3) */
    public const TEMPLATE = 'templates/tax48.xlsx';

    /** 양식 styles.xml 의 서식 번호: 본문 문자 / 본문 숫자(#,##0) / 합계 숫자 */
    private const S_TXT = 5, S_NUM = 9, S_TOT = 10;

    /**
     * 세무사 양식 파일에 값만 채운 엑셀 (원본 다담다 34b345eb, 2026-12-04)
     *  새로 그리면 테두리·회색 머리칸·글꼴·줄 높이·인쇄 설정이 빠지므로, 양식(xlsx = zip)을 열어 시트 XML 의 칸 값만 바꾼다.
     *  파란색 예시 줄은 지우고 실제 자료를 넣는다. (갑) 15줄을 넘으면 (을)에 잇고, (을)이 14줄을 넘으면 같은 서식으로 줄을 늘린다.
     */
    public function xlsx(array $t): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tax48');
        copy(resource_path(self::TEMPLATE), $tmp);
        $zip = new \ZipArchive;
        if ($zip->open($tmp) !== true) {
            throw new \RuntimeException('국세청 신고자료 양식 파일을 열지 못했습니다');
        }
        try {
            foreach ([1 => fn ($x) => $this->fillGap($x, $t, array_slice($t['rows'], 0, self::GAP_ROWS)),
                2 => fn ($x) => $this->fillEul($x, $t, array_slice($t['rows'], self::GAP_ROWS))] as $no => $fill) {
                $p = "xl/worksheets/sheet{$no}.xml";
                $xml = $zip->getFromName($p);
                if ($xml === false) {
                    throw new \RuntimeException("양식에 {$p} 가 없습니다");
                }
                $zip->addFromString($p, $fill($xml));
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private function fillGap(string $xml, array $t, array $rows): string
    {
        foreach (['A3' => $t['title'], 'D5' => $t['me']['company'], 'J5' => $t['me']['biz'], 'D6' => $t['me']['name'], 'J6' => $t['from'].' ~ '.$t['to']] as $ref => $v) {
            $xml = self::putS($xml, $ref, $v);
        }
        $body = '';
        for ($i = 0; $i < self::GAP_ROWS; $i++) {
            $body .= self::rowXml(10 + $i, $rows[$i] ?? null);
        }
        $xml = str_replace('@@ROWS@@', $body, self::dropRows($xml, 10, 24));
        $xml = self::setCell($xml, 'D25', self::cellN('D25', self::S_TOT, array_sum(array_column($rows, 'n')), 'SUM(D10:D24)'));
        $xml = self::setCell($xml, 'E25', self::cellN('E25', self::S_TOT, array_sum(array_column($rows, 'amt')), 'SUM(E10:E24)'));

        // 양식 맨 끝 줄은 "파란색 첫 줄은 입력 예시" 안내 — 예시 줄을 지웠으므로 합계 안내만 남긴다
        return self::putS($xml, 'A38', '※ 합계 행은 편의상 추가한 것으로 공식 서식에는 없습니다.');
    }

    private function fillEul(string $xml, array $t, array $rows): string
    {
        $n = max(self::EUL_ROWS, count($rows));
        $k = $n - self::EUL_ROWS;
        $xml = self::putS(self::putS($xml, 'A3', $t['title']), 'D5', $t['me']['biz']);
        $xml = self::dropRows($xml, 9, 22);
        if ($k > 0) {
            $xml = self::shiftRows($xml, 23, $k);
        }
        $body = '';
        for ($i = 0; $i < $n; $i++) {
            $body .= self::rowXml(9 + $i, $rows[$i] ?? null);
        }
        $xml = str_replace('@@ROWS@@', $body, $xml);
        $tot = 9 + $n;
        $xml = self::setCell($xml, "D{$tot}", self::cellN("D{$tot}", self::S_TOT, array_sum(array_column($rows, 'n')), 'SUM(D9:D'.($tot - 1).')'));

        return self::setCell($xml, "E{$tot}", self::cellN("E{$tot}", self::S_TOT, array_sum(array_column($rows, 'amt')), 'SUM(E9:E'.($tot - 1).')'));
    }

    private static function cellS(string $ref, string|int $s, mixed $v): string
    {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v);

        return $v === '' ? "<c r=\"{$ref}\" s=\"{$s}\"/>"
            : "<c r=\"{$ref}\" s=\"{$s}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">".htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
    }

    private static function cellN(string $ref, int $s, int|float $v, ?string $f = null): string
    {
        return "<c r=\"{$ref}\" s=\"{$s}\">".($f ? "<f>{$f}</f>" : '')."<v>{$v}</v></c>";
    }

    private static function setCell(string $xml, string $ref, string $html): string
    {
        $re = '/<c r="'.$ref.'"(?: [^>]*?)?(?:\/>|>.*?<\/c>)/s';
        if (! preg_match($re, $xml)) {
            throw new \RuntimeException("양식에 {$ref} 칸이 없습니다");
        }

        return preg_replace_callback($re, fn () => $html, $xml, 1);
    }

    /** 그 칸의 서식은 그대로 두고 글자만 바꾼다 */
    private static function putS(string $xml, string $ref, mixed $v): string
    {
        $s = preg_match('/<c r="'.$ref.'" s="(\d+)"/', $xml, $m) ? $m[1] : '0';

        return self::setCell($xml, $ref, self::cellS($ref, $s, $v));
    }

    /** 명세 한 줄 (없으면 서식만 있는 빈 줄). 일련번호·건수·금액은 숫자, 나머지는 글자 칸이라 앞자리 0 이 남는다 */
    private static function rowXml(int $no, ?array $r): string
    {
        $v = $r ? [$r['seq'], $r['ym'], $r['code'], $r['n'], $r['amt'], $r['biz'], $r['birth'], $r['name'], $r['mno'], $r['id'], $r['tel'], $r['hp'], $r['email']] : null;
        $o = "<row r=\"{$no}\">";
        foreach (range('A', 'M') as $i => $col) {
            $ref = $col.$no;
            $num = $i === 3 || $i === 4;
            $o .= match (true) {
                ! $v => "<c r=\"{$ref}\" s=\"".($num ? self::S_NUM : self::S_TXT).'"/>',
                $i === 0 => self::cellN($ref, self::S_TXT, (int) $v[0]),
                $num => self::cellN($ref, self::S_NUM, (int) $v[$i]),
                default => self::cellS($ref, self::S_TXT, $v[$i]),
            };
        }

        return $o.'</row>';
    }

    /** r1~r2 행을 지우고 그 자리에 @@ROWS@@ 표시를 남긴다 */
    private static function dropRows(string $xml, int $r1, int $r2): string
    {
        for ($r = $r1; $r <= $r2; $r++) {
            $re = '/<row r="'.$r.'"(?: [^>]*?)?(?:\/>|>.*?<\/row>)/s';
            if (! preg_match($re, $xml)) {
                throw new \RuntimeException("양식에 {$r}행이 없습니다");
            }
            $xml = preg_replace($re, $r === $r1 ? '@@ROWS@@' : '', $xml, 1);
        }

        return $xml;
    }

    /** from 행부터 k 줄 아래로 민다 ((을) 줄이 14개를 넘을 때) */
    private static function shiftRows(string $xml, int $from, int $k): string
    {
        $sh = fn ($n) => (int) $n >= $from ? (int) $n + $k : (int) $n;
        $xml = preg_replace_callback('/<row r="(\d+)"/', fn ($m) => '<row r="'.$sh($m[1]).'"', $xml);
        $xml = preg_replace_callback('/<c r="([A-Z]+)(\d+)"/', fn ($m) => '<c r="'.$m[1].$sh($m[2]).'"', $xml);
        $xml = preg_replace_callback('/<mergeCell ref="([A-Z]+)(\d+):([A-Z]+)(\d+)"\/>/', fn ($m) => '<mergeCell ref="'.$m[1].$sh($m[2]).':'.$m[3].$sh($m[4]).'"/>', $xml);

        return preg_replace_callback('/<dimension ref="A1:M(\d+)"\/>/', fn ($m) => '<dimension ref="A1:M'.((int) $m[1] + $k).'"/>', $xml);
    }
}

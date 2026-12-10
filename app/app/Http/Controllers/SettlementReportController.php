<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Services\Audit;
use App\Services\PgSettlementService;
use App\Services\SettlementReport;
use App\Services\Tax48Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 운영사: 판매자 정산 보고서 (원본 다담다 openmarket_settle_report.php · ajax_settle_pg.php).
 *  - 페이레터에서 카드 결제내역을 하루씩 불러와 누적 저장 → 카드결제 기준 정산금액 계산
 *  - 조회 전용: 주문·정산서는 바꾸지 않는다 (settle_pg_* 만 쓴다)
 */
class SettlementReportController extends Controller
{
    public function __construct(private PgSettlementService $pg, private SettlementReport $reports) {}

    public function show(Request $request): View
    {
        [$vendor, $rate, $from, $to, $src] = $this->params($request);
        $report = $vendor ? $this->reports->build($vendor, $from, $to, $rate, $src, $request->boolean('nopg')) : null;
        $loadedTo = $vendor ? $this->pg->loadedTo($vendor) : '';

        // 정산 묶음 기간으로 열린 경우: 불러오기 칸 = 아직 안 불러온 날 ~ 묶음 끝
        $plFrom = now()->subDays(7)->toDateString();
        $plTo = now()->subDay()->toDateString();
        $plDone = false;
        if ($from && $to) {
            $plTo = $to;
            $plFrom = $loadedTo !== '' && $loadedTo >= $from ? \Illuminate\Support\Carbon::parse($loadedTo)->addDay()->toDateString() : $from;
            if ($plFrom > $plTo) {
                $plDone = true;
                $plFrom = $from;
            }
        }

        // 원샷 [보고서](from/to/src)로 열면 자동 대사 (원본 2026-11-21 #5·#6): 불러오기 칸·기록 표는 숨기고,
        //  아직 확정 안 된 첫 승인일(그날 + 10일 이후 조회 기록 없음) ~ 묶음 끝을 날짜별로 다시 불러온 뒤 &synced=1 로 새로 고침.
        //  이미 있는 줄은 중복 저장 안 됨. 완료된 옛 묶음은 모두 확정이라 조회하지 않는다.
        $auto = $vendor && $from && $to && $src !== '';
        $sync = null;
        if ($auto && ! $request->has('synced') && $this->pg->clients()) {
            $syncFrom = $this->pg->unfinalFrom($vendor, $from, $to);
            $sync = $syncFrom !== '' ? ['from' => $syncFrom, 'to' => $to] : null;
        }
        $redo = $auto ? $request->fullUrlWithoutQuery(['synced', 'syncerr']) : '';

        return view('admin.settlement-report', [
            'auto' => $auto, 'sync' => $sync, 'synced' => $request->has('synced'), 'syncErr' => max(0, $request->integer('syncerr')), 'redo' => $redo,
            'vendors' => Vendor::orderBy('name')->get(['id', 'name']),
            'vendor' => $vendor, 'rate' => $rate, 'from' => $from, 'to' => $to, 'src' => $src, 'nopg' => $request->boolean('nopg'),
            'report' => $report,
            'loads' => $vendor ? DB::table('settle_pg_loads')->where('vendor_id', $vendor->id)->orderByDesc('id')->get() : collect(),
            'clients' => $this->pg->publicClients(),
            'storeCodes' => $vendor ? $vendor->stores()->pluck('code')->all() : [],
            'mailLogs' => $vendor ? DB::table('settle_mail_logs')->where('vendor_id', $vendor->id)->orderByDesc('id')->limit(3)->get() : collect(),
            'mailReady' => self::mailReady(),
            'plFrom' => $plFrom, 'plTo' => $plTo, 'plDone' => $plDone,
        ]);
    }

    /** 보고서를 xlsx 로 — 시트 1개: 종합 요약 + 대사 결과 + 결제·정산 내역 (원본 downloadXlsx 와 같은 구성) */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        [$vendor, $rate, $from, $to, $src] = $this->params($request);
        abort_unless($vendor, 404);
        $r = $this->reports->build($vendor, $from, $to, $rate, $src, $request->boolean('nopg'));
        abort_unless($r['report'], 404, '보고서 기간이 없어요.');
        [$bin, $name] = $this->workbook($r);

        return response($bin, 200, [
            'Content-Type' => self::XLSX,
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', $name, 'settlement-report.xlsx'),
        ]);
    }

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @return array{0:string,1:string} [xlsx 내용, 파일 이름] — 엑셀 다운로드와 메일 첨부가 같은 파일을 쓴다 */
    private function workbook(array $r): array
    {
        $x = $r['report'];
        $P = fn (array $rows) => SettlementReport::plain($rows);
        $sheet = [[$r['store'].' 정산 보고서'], ['기간', $r['S'].' ~ '.$r['E']], ['작성일', now()->toDateString()], [],
            ['종합 요약'], $x['smHead'], ...$P($x['sm']), [],
            ['대사 결과'], $x['chkHead'], ...$P($x['chk']), [],
            ['결제·정산 내역'], $P([$x['head']])[0], ...$P($x['rows'])];
        $bin = \App\Services\SimpleXlsx::make(['정산보고서' => $sheet], ['정산보고서' => [17, 18, 8, 26, 13, 13, 14]]);
        $name = '정산보고서_'.preg_replace('/[\\\\\/:*?"<>|]/u', '_', $r['store']).'_'.$r['S'].'_'.$r['E'].'.xlsx';

        return [$bin, $name];
    }

    /** 실제로 보낼 수 있는 메일 설정인가 — log 는 기록만 하고 보내지 않으므로 '보냈다'고 하면 안 된다 */
    public static function mailReady(): bool
    {
        return config('mail.default') !== 'log' && ! in_array((string) config('mail.from.address'), ['', 'hello@example.com'], true);
    }

    /** 보고서 메일 발송: 본문 = 지금 기간의 보고서, 첨부 = 같은 엑셀 (원본 ajax_settle_pg.php mode=mail). 발송 기록만 남긴다 */
    public function mail(Request $request): \Illuminate\Http\RedirectResponse
    {
        $fail = fn (string $m) => back()->withInput()->withErrors(['mail' => $m]);
        $tos = array_values(array_unique(preg_split('/[\s,;]+/', (string) $request->input('mail_to'), -1, PREG_SPLIT_NO_EMPTY)));
        $subject = mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', (string) $request->input('subject'))), 0, 150);
        $memo = trim((string) $request->input('memo'));
        if (! $tos || count($tos) > 5) {
            return $fail($tos ? '받는 사람은 5명까지예요.' : '받는 사람 메일 주소를 적어 주세요.');
        }
        foreach ($tos as $t) {
            if (! filter_var($t, FILTER_VALIDATE_EMAIL)) {
                return $fail('메일 주소 형식이 맞지 않아요: '.$t);
            }
        }
        if ($subject === '' || mb_strlen($memo) > 5000) {
            return $fail($subject === '' ? '제목을 적어 주세요.' : '전할 말은 5,000자까지예요.');
        }
        if (! self::mailReady()) {
            return $fail('메일 보내기 설정이 없어 보내지 못했어요 (서버 .env 의 MAIL_*).');
        }
        [$vendor, $rate, $from, $to, $src] = $this->params($request);
        $r = $vendor && $from ? $this->reports->build($vendor, $from, $to, $rate, $src, $request->boolean('nopg')) : null;
        if (! $r || ! $r['report']) {
            return $fail('보고서 내용이 비어 있어요. 기간을 적용한 뒤 다시 눌러 주세요.');
        }

        $html = view('mail.settlement-report', ['report' => $r, 'rate' => $rate, 'memo' => $memo, 'hideNo' => $request->boolean('hide_no')])->render();
        $html = (new \TijsVerkoyen\CssToInlineStyles\CssToInlineStyles)->convert($html);
        [$bin, $name] = $this->workbook($r);
        $failed = [];
        foreach ($tos as $t) {
            try {
                \Illuminate\Support\Facades\Mail::html($html, fn ($m) => $m->to($t)->from((string) config('mail.from.address'), \App\Models\Setting::brand())
                    ->subject($subject)->attachData($bin, $name, ['mime' => self::XLSX]));
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $t;
            }
        }
        DB::table('settle_mail_logs')->insert(['vendor_id' => $vendor->id, 'mail_to' => mb_substr(implode(', ', $tos), 0, 250), 'subject' => $subject,
            'period_from' => $r['S'], 'period_to' => $r['E'], 'ok' => ! $failed, 'user_id' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('settlement.report_mailed', $vendor, "정산 보고서 메일 {$r['S']} ~ {$r['E']} · 받는 사람 ".count($tos).'명'.($failed ? ' · 실패 '.count($failed).'명' : ''));
        if ($failed) {
            $sent = array_diff($tos, $failed);

            return $fail('발송 실패: '.implode(', ', $failed).($sent ? ' (보낸 곳: '.implode(', ', $sent).')' : ''));
        }

        return back()->with('status', '보고서를 메일로 보냈어요: '.implode(', ', $tos));
    }

    /** 국세청 신고자료 — 부가가치세법 시행규칙 별지 제48호 월별 거래 명세(판매대행자료). 조회 전용 (원본 openmarket_tax48.php) */
    public function tax48(Request $request, Tax48Report $tax): View
    {
        [$y, $q] = $this->quarter($request);

        return view('admin.tax48', ['t' => $tax->build($y, $q), 'y' => $y, 'q' => $q, 'codes' => $this->codes($request)]);
    }

    /** 홈택스 전산매체제출용 엑셀 (판매대행자료 DATA RECORD). 구분코드를 고르지 않았거나 인적사항이 모자라면 화면으로 돌려보낸다 */
    public function tax48Hometax(Request $request, Tax48Report $tax): \Symfony\Component\HttpFoundation\Response
    {
        [$y, $q] = $this->quarter($request);
        $codes = $this->codes($request);
        $back = fn () => redirect()->route('admin.settlements.tax48', ['y' => $y, 'q' => $q, 'code' => $codes]);
        $t = $tax->build($y, $q);
        if (! $t['ok']) {
            return $back();
        }
        try {
            $h = $tax->hometax($t, $codes);
        } catch (\RuntimeException $e) {
            return $back()->withErrors(['hometax' => $e->getMessage()]);
        }
        Audit::log('settlement.tax48_hometax', null, "국세청 판매대행자료(홈택스 제출용) {$y}년 {$q}분기 (".count($h['rows']).'줄 · '.number_format($h['n']).'건 · '.number_format($h['amt']).'원)');

        return response($tax->hometaxXlsx($h), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', $h['name']),
        ]);
    }

    /** @return array<string, string> 화면에서 고른 구분코드 ('구분|결제수단 값' => 코드) */
    private function codes(Request $request): array
    {
        $in = $request->query('code');

        return is_array($in) ? array_filter(array_map(fn ($v) => is_string($v) && isset(Tax48Report::CODES[$v]) ? $v : '', $in), fn ($v, $k) => is_string($k), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** 세무사 양식(갑·을) 엑셀. 막는 사유가 하나라도 있으면 내려주지 않는다 */
    public function tax48Export(Request $request, Tax48Report $tax): \Symfony\Component\HttpFoundation\Response
    {
        [$y, $q] = $this->quarter($request);
        $t = $tax->build($y, $q);
        if (! $t['ok']) {
            return redirect()->route('admin.settlements.tax48', ['y' => $y, 'q' => $q]);
        }
        Audit::log('settlement.tax48_export', null, "국세청 신고자료(별지 48호) 엑셀 {$y}년 {$q}분기 (".count($t['rows']).'줄)');

        return response($tax->xlsx($t), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', "별지48호_월별거래명세_판매대행자료_{$y}년{$q}분기.xlsx", "tax48_{$y}Q{$q}.xlsx"),
        ]);
    }

    /** @return array{0:int,1:int} 고른 연도·분기. 없으면 가장 최근에 끝난 분기 */
    private function quarter(Request $request): array
    {
        $last = now()->startOfQuarter()->subDay();
        $y = (string) $request->query('y');
        $q = (string) $request->query('q');

        return [preg_match('/^20\d{2}$/', $y) ? (int) $y : $last->year, preg_match('/^[1-4]$/', $q) ? (int) $q : $last->quarter];
    }

    /** 페이레터 하루치 불러오기 — 화면이 날짜마다 1번씩 부른다(타임아웃 방지) */
    public function load(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:vendors,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'load_id' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', 'max:200'],
        ]);
        $vendor = Vendor::findOrFail($data['vendor_id']);
        $res = $this->pg->loadDay($vendor, $data['date'], $data['load_id'] ?? null, (string) ($data['label'] ?? '페이레터 불러오기'), $request->user()?->id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function destroyLoad(Vendor $vendor, int $load): JsonResponse
    {
        $n = $this->pg->deleteLoad($vendor, $load);
        Audit::log('settlement.pg_load_deleted', $vendor, "페이레터 불러오기 #{$load} 삭제 ({$n}줄)");

        return response()->json(['ok' => true, 'deleted' => $n]);
    }

    /** @return array{0:?Vendor,1:float,2:?string,3:?string,4:string} */
    private function params(Request $request): array
    {
        $vendor = $request->integer('vendor') ? Vendor::find($request->integer('vendor')) : null;
        $rate = is_numeric($request->input('rate')) ? (float) $request->input('rate') : (float) config('siren.card_settle_rate');
        $rate = max(0, min(100, $rate));
        $from = PgSettlementService::isYmd($request->input('from')) ? $request->input('from') : null;
        $to = PgSettlementService::isYmd($request->input('to')) ? $request->input('to') : null;
        if (! $from || ! $to || $from > $to) {
            $from = $to = null;
        }
        $src = in_array($request->input('src'), ['pending', 'done'], true) ? $request->input('src') : '';

        return [$vendor, $rate, $from, $to, $src];
    }
}

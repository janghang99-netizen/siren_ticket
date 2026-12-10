{{-- 정산 보고서 메일 본문. 보낼 때 <style> 을 각 칸에 직접 적어 넣는다(메일 프로그램이 <style> 을 지워도 표 모양이 남게) --}}
@php($r = $report['report'])
<!doctype html>
<html lang="ko">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
<style>
    body { font-family: 'Malgun Gothic', 'Apple SD Gothic Neo', sans-serif; color: #111827; margin: 0; padding: 16px; font-size: 13px; }
    h2 { font-size: 18px; margin: 0 0 4px; }
    h3 { font-size: 15px; margin: 22px 0 8px; padding-left: 8px; border-left: 4px solid #4f46e5; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
    th { background-color: #f3f4f6; border: 1px solid #d1d5db; padding: 6px; font-size: 12px; text-align: center; }
    td { border: 1px solid #d1d5db; padding: 6px; font-size: 12px; line-height: 1.5; }
    td.n { text-align: right; white-space: nowrap; }
    tr.tot td { background-color: #eef2ff; font-weight: 700; }
    tr.grand td { background-color: #ecfdf5; font-weight: 700; font-size: 15px; }
    tr.dtop td { border-top: 2px solid #9ca3af; }
    tr.dsum td { background-color: #f9fafb; font-weight: 600; }
    td.sr-ok { color: #059669; font-weight: 700; }
    td.sr-mute { color: #9ca3af; }
    td.sr-bad { color: #dc2626; font-weight: 700; }
    .sr-no { white-space: pre-line; }
    .hide-no .sr-no { display: none; }
    .sr-help th { width: 230px; text-align: left; }
    .sub { color: #6b7280; font-size: 12px; }
    .memo { margin: 0 0 16px; padding: 10px 14px; border: 1px solid #e5e7eb; background-color: #f9fafb; font-size: 14px; line-height: 1.7; }
</style>
</head>
<body>
@if ($memo !== '')<div class="memo">{!! nl2br(e($memo)) !!}</div>@endif
<h2>{{ $report['store'] }} 정산 보고서</h2>
<p class="sub">기간 {{ $report['S'] }} ~ {{ $report['E'] }} · 작성일 {{ now()->toDateString() }}</p>
<h3>종합 요약</h3>
@include('admin.partials.report-table', ['head' => $r['smHead'], 'rows' => $r['sm'], 'cls' => $r['smCls']])
<h3>대사 결과</h3>
@include('admin.partials.report-table', ['head' => $r['chkHead'], 'rows' => $r['chk'], 'cls' => [], 'tcls' => 'sr-chk'])
<p class="sub">정산금액 = 페이레터 카드결제 합계 − 이용료 {{ \App\Services\SettlementReport::pct($rate) }}% − 부가세(이용료의 {{ \App\Services\SettlementReport::pct($report['vat']) }}%).</p>
<h3>결제·정산 내역</h3>
@include('admin.partials.report-table', ['head' => $r['head'], 'rows' => $r['rows'], 'cls' => $r['cls'], 'tcls' => 'sr-one'.($hideNo ? ' hide-no' : '')])
<h3>표 읽는 법</h3>
<table class="sr-help">@foreach ($r['help'] as $h)<tr><th>{{ $h[0] }}</th><td>{{ $h[1] }}</td></tr>@endforeach</table>
<p class="sub">{{ $site['brand_name'] }} 정산 보고서 · 같은 내용의 엑셀 파일을 첨부했습니다.</p>
</body>
</html>

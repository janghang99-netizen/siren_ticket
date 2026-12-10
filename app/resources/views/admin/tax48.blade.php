@extends('layouts.backoffice')
@section('title', '국세청 신고자료')
@section('eyebrow', '정산')

@section('actions')
    <a href="{{ route('admin.settlements.index') }}" class="btn-ghost !py-2.5 text-sm">원샷 판매자 정산</a>
@endsection

@section('content')
    <p class="mb-4 text-sm text-mist">월별 거래 명세(판매대행자료) · 부가가치세법 시행규칙 별지 제48호서식 — 판매자(의뢰업체)별·월별 카드 결제 건수와 금액(부가세 포함). 조회 전용이에요.</p>

    <form method="GET" class="mb-5 flex flex-wrap items-end gap-2 rounded-3xl bg-white p-5 ring-1 ring-ink/5">
        <div><label class="label" for="y">연도</label>
            <select id="y" name="y" class="field num !py-2">@foreach (range(now()->year, now()->year - 3) as $yy)<option value="{{ $yy }}" @selected($yy === $y)>{{ $yy }}년</option>@endforeach</select></div>
        <div><label class="label" for="q">신고 분기</label>
            <select id="q" name="q" class="field !py-2">@foreach (range(1, 4) as $qq)<option value="{{ $qq }}" @selected($qq === $q)>제{{ $qq }}분기 ({{ ($qq - 1) * 3 + 1 }}~{{ $qq * 3 }}월)</option>@endforeach</select></div>
        <button class="btn-ink !py-2.5 text-sm">조회</button>
    </form>

    @if ($t['ok'])
        <div class="mb-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm leading-7 text-ink">
            <b>신고자료를 만들 수 있어요</b><br>
            {{ $t['title'] }} · 의뢰업체 줄 <span class="num">{{ number_format(count($t['rows'])) }}</span>개 · 판매대행 <span class="num">{{ number_format($t['sum_n']) }}</span>건 · <span class="num">{{ number_format($t['sum_amt']) }}</span>원
        </div>
    @else
        <div class="mb-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm leading-7 text-ink">
            <b>아직 신고자료를 만들 수 없어요</b> — 아래 {{ count($t['block']) }}가지를 먼저 해결하세요.
            <ul>
                @foreach ($t['block'] as $b)
                    <li>· @if ($b['who'])<b>{{ $b['who'] }}</b> : @endif{{ $b['msg'] }}
                        @isset($b['from'])<a class="row-link" target="_blank" href="{{ route('admin.settlements.report', ['vendor' => $b['vendor'], 'from' => $b['from'], 'to' => $b['to'], 'src' => 'done']) }}">정산 보고서 열기</a>@endisset
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($t['warn'])
        <div class="mb-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-7 text-ink">
            <b>확인할 점</b> (신고자료 작성을 막지는 않아요)
            <ul>@foreach ($t['warn'] as $b)<li>· <b>{{ $b['who'] }}</b> : {{ $b['msg'] }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="my-5">
        @if ($t['ok'])
            <a href="{{ route('admin.settlements.tax48.export', ['y' => $y, 'q' => $q]) }}" class="btn-ink">신고자료 엑셀 내려받기 (별지 제48호 양식)</a>
        @else
            <button type="button" class="btn-ink opacity-40" disabled>신고자료 엑셀 내려받기 (별지 제48호 양식)</button>
        @endif
    </div>

    <h2 class="mb-2 font-bold">제출자</h2>
    <dl class="mb-6 grid max-w-3xl gap-x-6 gap-y-2 rounded-3xl bg-white p-5 text-sm ring-1 ring-ink/5 sm:grid-cols-2">
        @foreach (['① 상호(법인명)' => $t['me']['company'], '② 사업자등록번호' => $t['me']['biz'], '③ 성명(대표자)' => $t['me']['name'], '④ 거래기간' => $t['from'].' ~ '.$t['to']] as $k => $val)
            <div class="flex justify-between gap-3"><dt class="text-mist">{{ $k }}</dt><dd class="num">{{ $val ?: '-' }}</dd></div>
        @endforeach
    </dl>

    <h2 class="mb-2 font-bold">거래 명세 미리보기 — {{ $t['title'] }}</h2>
    <div class="overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[1080px] whitespace-nowrap text-xs">
            <thead class="border-b border-ink/5 text-left text-mist">
                <tr>@foreach (['⑤ 번호', '⑥ 연월', '⑦ 코드', '⑧ 건수', '⑨ 금액', '상호(참고)', '⑩ 사업자등록번호', '⑪ 생년월일', '⑫ 대표자', '⑬ 관리번호', '⑭ 아이디', '⑮ 전화번호', '휴대전화번호', '전자우편'] as $h)<th class="px-3 py-3 font-semibold">{{ $h }}</th>@endforeach</tr>
            </thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($t['rows'] as $r)
                    <tr>
                        <td class="num px-3 py-2">{{ $r['seq'] }}</td><td class="num px-3 py-2">{{ $r['ym'] }}</td><td class="px-3 py-2">{{ $r['code'] }}</td>
                        <td class="num px-3 py-2 text-right">{{ number_format($r['n']) }}</td><td class="num px-3 py-2 text-right">{{ number_format($r['amt']) }}</td>
                        @foreach (['company', 'biz', 'birth', 'name', 'mno', 'id', 'tel', 'hp', 'email'] as $k)<td class="px-3 py-2">{{ $r[$k] }}</td>@endforeach
                    </tr>
                @empty
                    <tr><td colspan="14" class="px-3 py-8 text-center text-mist">이 분기에 넣을 카드 결제가 없어요.</td></tr>
                @endforelse
            </tbody>
            @if ($t['rows'])
                <tfoot class="border-t border-ink/10 bg-ink/[0.03] font-bold"><tr><td colspan="3" class="px-3 py-2">합계</td><td class="num px-3 py-2 text-right">{{ number_format($t['sum_n']) }}</td><td class="num px-3 py-2 text-right">{{ number_format($t['sum_amt']) }}</td><td colspan="9"></td></tr></tfoot>
            @endif
        </table>
    </div>

    @if ($t['methods'])
        <h2 class="mb-2 mt-6 font-bold">결제수단별 내역 · 홈택스 제출용 <span class="text-sm font-normal text-mist">별지 제48호 엑셀에는 넣지 않아요</span></h2>
        <form method="GET" action="{{ route('admin.settlements.tax48.hometax') }}" id="txHome">
        <input type="hidden" name="y" value="{{ $y }}"><input type="hidden" name="q" value="{{ $q }}">
        <div class="max-w-5xl overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
            <table class="w-full whitespace-nowrap text-xs">
                <thead class="border-b border-ink/5 text-left text-mist">
                    <tr>@foreach (['판매자', '연월', '구분', '결제수단 값(페이레터)', '승인 건수', '취소 건수', '건수 합', '금액(승인 − 취소)', '구분코드'] as $h)<th class="px-3 py-3 font-semibold">{{ $h }}</th>@endforeach</tr>
                </thead>
                <tbody class="divide-y divide-ink/5">
                    @foreach ($t['methods'] as $m)
                        <tr>
                            <td class="px-3 py-2">{{ $m['who'] }}</td><td class="num px-3 py-2">{{ $m['ym'] }}</td><td class="px-3 py-2">{{ $m['kind'] }}</td>
                            <td class="px-3 py-2">@if ($m['method'] === '')<span class="text-mist">(값 없음)</span>@else{{ $m['method'] }}@endif</td>
                            <td class="num px-3 py-2 text-right">{{ number_format($m['n_ok']) }}</td><td class="num px-3 py-2 text-right">{{ number_format($m['n_cc']) }}</td>
                            <td class="num px-3 py-2 text-right">{{ number_format($m['n_ok'] + $m['n_cc']) }}</td><td class="num px-3 py-2 text-right">{{ number_format($m['amt']) }}</td>
                            <td class="px-3 py-1.5">
                                <select name="code[{{ $m['key'] }}]" data-key="{{ $m['key'] }}" class="field !w-auto !py-1 text-xs" aria-label="{{ $m['who'] }} {{ $m['ym'] }} 구분코드">
                                    <option value="">선택</option>
                                    @foreach (\App\Services\Tax48Report::CODES as $c => $label)<option value="{{ $c }}" @selected(($codes[$m['key']] ?? $m['code']) === $c)>{{ $label }}</option>@endforeach
                                </select>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <ul class="mt-2 space-y-1 text-xs text-mist">
            <li>· 국세청 제출양식은 금액을 <b>월별·결제수단별로 나눠</b> 구분코드와 함께 적어요. 구분코드는 자동으로 골라 두었으니 확인하고, 다르면 바꾸세요(같은 결제수단 값은 함께 바뀌어요).</li>
            <li>· T(선불)·D(직불)는 현금영수증이 발급되지 않은 경우에만 써요. 머니·포인트 결제에 현금영수증이 발급됐다면 세무사에게 T 와 A 중 무엇인지 확인하세요.</li>
        </ul>
        @error('hometax')<p class="mt-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-ink">{{ $message }}</p>@enderror
        <div class="my-4">
            @if ($t['ok'])
                <button class="btn-ink">홈택스 제출용 엑셀 내려받기</button>
            @else
                <button type="button" class="btn-ink opacity-40" disabled>홈택스 제출용 엑셀 내려받기</button>
            @endif
        </div>
        </form>
        <p class="text-xs text-mist">· 홈택스 → 신청/제출 → 전산매체제출 → 민원종류검색(민원유형 '수집(자료)', 민원명 '판매') → '판매대행자료'에 올리는 파일이에요. 위의 별지 제48호 양식 엑셀은 보관·확인용이라 홈택스에는 올라가지 않아요.</p>
        <script>
            document.querySelectorAll('#txHome select[data-key]').forEach((sel, _, all) => sel.addEventListener('change', () => {
                all.forEach(o => { if (o.dataset.key === sel.dataset.key) o.value = sel.value; });
            }));
        </script>
    @endif

    <ul class="mt-3 space-y-1 text-xs text-mist">
        <li>· 건수는 국세청 제출양식대로 <b>결제와 취소를 각각 1건</b>으로 세요(결제 후 취소 = 2건). 금액은 승인 − 취소예요.</li>
        <li>· 페이레터로 결제된 카드 결제만 넣어요. 매장이 직접 받은 현금·계좌이체는 빠져요.</li>
        <li>· 카드 승인일이 속한 달에 넣고, 취소 금액은 원래 결제한 달에서 빼요. 이용료를 빼기 전 금액이에요.</li>
        <li>· 부분취소는 페이레터 자동 조회에 반영되지 않아요. 분기 중 부분취소가 있었다면 정산 보고서에서 금액을 확인하세요.</li>
        <li>· 빈칸은 값이 없는 항목이에요. 상호(참고)는 화면 확인용이라 엑셀에 넣지 않아요. 15줄을 넘으면 (을) 시트에 이어져요.</li>
    </ul>
@endsection

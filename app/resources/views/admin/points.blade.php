@extends('layouts.backoffice')
@section('title', '유상 포인트')
@section('eyebrow', '충전 포인트 원장 · 등록 면제 한도')

@section('content')
    @php
        $won = fn ($n) => number_format($n).'원';
        $tone = fn ($pct) => $pct >= $caps['block'] ? 'bg-signal' : ($pct >= 60 ? 'bg-amber-500' : 'bg-ink');
    @endphp

    @php $refundWaiting = \App\Models\PointRefund::where('status', 'requested')->count(); @endphp
    <p class="mb-4 text-right text-sm"><a href="{{ route('admin.points.refunds.index') }}" class="font-semibold text-stick">환급 신청{{ $refundWaiting ? ' · 입금 대기 '.$refundWaiting.'건' : '' }} →</a></p>

    @unless ($enabled)
        <p class="mb-5 rounded-2xl bg-white px-5 py-4 text-sm ring-1 ring-ink/5">포인트 충전은 아직 <b>꺼져 있어요</b>. 결제 연동·환불·약관이 준비된 뒤에 켭니다. 지금은 원장과 대사만 돌아갑니다.</p>
    @endunless

    <div class="mb-5 grid gap-3 sm:grid-cols-3">
        <div class="rounded-3xl bg-white p-5 ring-1 ring-ink/5">
            <p class="text-xs text-mist">발행잔액 (미사용 포인트 합계)</p>
            <p class="num mt-1 text-2xl font-black">{{ $won($usage['outstanding']) }}</p>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-ink/10"><div class="h-full {{ $tone($usage['balance_pct']) }}" style="width: {{ min(100, $usage['balance_pct']) }}%"></div></div>
            <p class="mt-1 text-xs text-mist">면제 한도 {{ $won($caps['balance']) }}의 {{ $usage['balance_pct'] }}%</p>
        </div>
        <div class="rounded-3xl bg-white p-5 ring-1 ring-ink/5">
            <p class="text-xs text-mist">연간 발행액 (올해 누계 · 최근 12개월 중 큰 쪽)</p>
            <p class="num mt-1 text-2xl font-black">{{ $won(max($usage['issued_year'], $usage['issued_12m'])) }}</p>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-ink/10"><div class="h-full {{ $tone($usage['issued_pct']) }}" style="width: {{ min(100, $usage['issued_pct']) }}%"></div></div>
            <p class="mt-1 text-xs text-mist">면제 한도 {{ $won($caps['yearly']) }}의 {{ $usage['issued_pct'] }}%</p>
        </div>
        <div @class(['rounded-3xl p-5', 'bg-ink text-paper' => $usage['charging_allowed'] && $frozen === 0, 'bg-signal text-white' => ! $usage['charging_allowed'] || $frozen > 0])>
            <p class="text-xs opacity-70">상태</p>
            <p class="mt-1 text-2xl font-black">{{ ! $usage['charging_allowed'] ? '신규 충전 차단' : ($frozen > 0 ? '동결 계정 '.$frozen.'개' : '이상 없음') }}</p>
            <p class="text-xs opacity-70">한도의 {{ $caps['block'] }}%에 닿으면 신규 충전을 스스로 막아요. 대사에서 어긋난 계정은 동결돼요.</p>
        </div>
    </div>

    <section class="mb-6 rounded-3xl bg-white p-6 text-sm leading-relaxed ring-1 ring-ink/5">
        <h2 class="font-bold">알아 둘 것</h2>
        <ul class="mt-2 list-disc space-y-1 pl-5 text-ink/80">
            <li>발행잔액 30억 원, 연간 총발행액 500억 원 — <b>둘 다 미만</b>이어야 등록 없이 운영할 수 있어요 (전자금융거래법 시행령 제15조 제5항).</li>
            <li>산정 기준(전자금융감독규정 제42조): 발행잔액은 분기 말 미상환 잔액의 평균, 연간 총발행액은 직전 사업연도에 발행한 총액이에요. 무상분·취소분을 어떻게 셀지는 규정에 없어, 이 화면은 지금 잔액과 취소를 빼지 않은 발행액으로 더 엄격하게 봅니다.</li>
            <li>유상 포인트는 관리자가 손으로 주거나 뺄 수 없어요. 결제·취소·환급 기록으로만 움직입니다.</li>
        </ul>
    </section>

    <h2 class="mb-3 text-lg font-bold">일일 마감</h2>
    <div class="mb-6 overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[760px] text-sm">
            <thead class="border-b border-ink/5 text-left text-xs text-mist"><tr><th class="px-5 py-3 font-semibold">날짜</th><th class="px-3 py-3 font-semibold">충전</th><th class="px-3 py-3 font-semibold">사용</th><th class="px-3 py-3 font-semibold">취소 복구</th><th class="px-3 py-3 font-semibold">환급</th><th class="px-3 py-3 font-semibold">소멸</th><th class="px-3 py-3 font-semibold">발행잔액</th><th class="px-5 py-3 font-semibold">대사</th></tr></thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($stats as $s)
                    <tr>
                        <td class="num px-5 py-3">{{ $s->date->format('Y.m.d') }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->charged) }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->spent) }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->restored) }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->refunded) }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->expired) }}</td>
                        <td class="num px-3 py-3">{{ number_format($s->outstanding) }}</td>
                        <td class="px-5 py-3 text-xs">@if ($s->mismatches)<b class="text-signal">불일치 {{ $s->mismatches }}개 계정</b>@else 이상 없음 ({{ number_format($s->accounts) }}개 계정)@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-5 py-8 text-center text-mist">아직 마감 기록이 없어요. 매일 04:20에 자동으로 만들어요.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @php $batchStatus = ['sealed' => '묶음 (체인 전)', 'sent' => '보냄 · 확인 중', 'confirmed' => '체인에 기록됨', 'conflict' => '체인과 불일치']; @endphp
    <h2 class="mb-1 text-lg font-bold">체인 기록 (원장 앵커)</h2>
    <p class="mb-3 text-xs text-mist">
        원장 줄을 묶어 해시 하나만 체인에 적어요. 포인트·잔액·개인정보는 올라가지 않아요.
        {{ $anchor['on'] ? '체인: '.$anchor['network'].($anchor['contract'] ? ' · '.$anchor['contract'] : ' · 컨트랙트 미배포') : '지금은 묶기만 하고 체인에는 올리지 않아요 (SIREN_POINTS_ANCHOR 꺼짐).' }}
        아직 묶이지 않은 줄 {{ number_format($anchor['unsealed']) }}개.
    </p>
    <div class="mb-6 overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[760px] text-sm">
            <thead class="border-b border-ink/5 text-left text-xs text-mist"><tr><th class="px-5 py-3 font-semibold">묶음</th><th class="px-3 py-3 font-semibold">때</th><th class="px-3 py-3 font-semibold">원장 줄</th><th class="px-3 py-3 font-semibold">해시</th><th class="px-5 py-3 font-semibold">상태</th></tr></thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($batches as $b)
                    <tr>
                        <td class="num px-5 py-3">#{{ $b->id }}</td>
                        <td class="num px-3 py-3 text-xs">{{ $b->created_at->format('Y.m.d H:i') }}</td>
                        <td class="num px-3 py-3 text-xs">{{ number_format($b->entry_count) }}줄 (#{{ $b->from_entry_id }}–#{{ $b->to_entry_id }})</td>
                        <td class="num px-3 py-3 text-[11px]" title="{{ $b->seal_hash }}">{{ substr($b->seal_hash, 0, 16) }}…</td>
                        <td class="px-5 py-3 text-xs">
                            <span @class(['font-bold text-signal' => $b->status === 'conflict'])>{{ $batchStatus[$b->status] ?? $b->status }}</span>
                            @if ($b->tx_hash && $anchor['explorer']) · <a class="underline" target="_blank" rel="noopener" href="{{ $anchor['explorer'] }}/tx/{{ $b->tx_hash }}">거래 보기</a>@endif
                            @if ($b->last_error)<br><span class="text-signal">{{ $b->last_error }}</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-8 text-center text-mist">아직 묶음이 없어요. 매일 04:40에 전날까지의 원장을 묶어요.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-bold">계정</h2>
        <form method="GET" class="flex gap-2">
            <input name="q" value="{{ request('q') }}" placeholder="이름 · 휴대폰" class="rounded-full border border-ink/10 bg-white px-4 py-2 text-sm">
            <select name="status" class="rounded-full border border-ink/10 bg-white px-4 py-2 text-sm">
                <option value="">전체</option>
                <option value="active" @selected(request('status') === 'active')>정상</option>
                <option value="frozen" @selected(request('status') === 'frozen')>동결</option>
            </select>
            <button class="btn-ink !py-2 text-sm">찾기</button>
        </form>
    </div>
    <div class="overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[640px] text-sm">
            <thead class="border-b border-ink/5 text-left text-xs text-mist"><tr><th class="px-5 py-3 font-semibold">회원</th><th class="px-3 py-3 font-semibold">잔액</th><th class="px-3 py-3 font-semibold">원장 줄 수</th><th class="px-5 py-3 font-semibold">상태</th></tr></thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($accounts as $a)
                    <tr>
                        <td class="px-5 py-3"><a class="font-semibold underline" href="{{ route('admin.points.show', $a) }}">{{ $a->member?->name ?? '회원 #'.$a->member_id }}</a> <span class="num text-xs text-mist">{{ $a->member?->maskedPhone() }}</span></td>
                        <td class="num px-3 py-3">{{ number_format($a->balance) }}</td>
                        <td class="num px-3 py-3">{{ number_format($a->last_seq) }}</td>
                        <td class="px-5 py-3 text-xs">@if ($a->status === 'frozen')<b class="text-signal">동결</b> · {{ $a->frozen_reason }}@else 정상 @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-5 py-8 text-center text-mist">포인트 계정이 아직 없어요.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $accounts->links() }}</div>
@endsection

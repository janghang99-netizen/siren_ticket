@extends('layouts.fan')
@section('title', '내 포인트')

@section('content')
    @php $types = ['charge' => '충전', 'spend' => '사용', 'restore' => '취소 환원', 'refund' => '환급 신청', 'refund_revert' => '환급 취소', 'expire' => '소멸', 'adjust' => '정정']; @endphp
    <p class="eyebrow mt-2">내 포인트</p>
    <div class="mt-2 rounded-3xl bg-ink p-6 text-paper">
        <p class="text-xs opacity-70">쓸 수 있는 포인트</p>
        <p class="num mt-1 text-3xl font-black">{{ number_format($account?->balance ?? 0) }}<span class="font-sans text-base">원</span></p>
        <p class="mt-2 text-xs opacity-70">1포인트 = 1원 · 사이트 안 매장 주문에 쓸 수 있어요. 다른 사람에게 줄 수 없어요. <a href="{{ route('policy', 'points') }}" class="underline">약관</a></p>
    </div>

    @if ($account?->status === 'frozen')
        <p class="mt-3 rounded-2xl bg-white px-4 py-3 text-sm text-signal ring-1 ring-ink/10">계정을 확인하고 있어 지금은 포인트를 쓸 수 없어요. 고객센터로 문의해 주세요.</p>
    @endif
    @unless ($enabled)
        <p class="mt-3 rounded-2xl bg-white/70 px-4 py-3 text-sm ring-1 ring-ink/10">포인트 충전과 결제는 준비 중이에요.</p>
    @endunless

    @if ($lots->isNotEmpty())
        <h2 class="mb-2 mt-6 font-bold">유효기간</h2>
        <ul class="divide-y divide-ink/5 rounded-3xl bg-white px-5 text-sm ring-1 ring-ink/5">
            @foreach ($lots as $lot)
                <li class="flex items-center justify-between py-3">
                    <span class="num font-semibold">{{ number_format($lot->remaining) }}원</span>
                    <span class="num text-xs text-mist">{{ $lot->expires_at ? $lot->expires_at->format('Y.m.d').' 까지' : '기한 없음' }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    @if (($account?->balance ?? 0) > 0 || $refunds->isNotEmpty())
        <div class="mt-6 flex items-center justify-between">
            <h2 class="font-bold">환급</h2>
            <a href="{{ route('member.points.refund') }}" class="text-sm font-semibold text-stick">환급 신청 →</a>
        </div>
        @if ($refunds->isNotEmpty())
            <ul class="mt-2 divide-y divide-ink/5 rounded-3xl bg-white px-5 text-sm ring-1 ring-ink/5">
                @foreach ($refunds as $r)
                    <li class="flex items-center justify-between gap-3 py-3">
                        <div><p class="font-semibold">{{ $r->statusLabel() }}</p><p class="num text-xs text-mist">{{ $r->created_at->format('Y.m.d H:i') }} · {{ number_format($r->amount) }}포인트</p></div>
                        <p class="num font-bold">{{ number_format($r->payout) }}원</p>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif

    <h2 class="mb-2 mt-6 font-bold">내역</h2>
    <ul class="divide-y divide-ink/5 rounded-3xl bg-white px-5 text-sm ring-1 ring-ink/5">
        @forelse ($entries ?? [] as $e)
            <li class="flex items-center justify-between gap-3 py-3">
                <div class="min-w-0">
                    <p class="font-semibold">{{ $types[$e->type] ?? $e->type }}</p>
                    <p class="num truncate text-xs text-mist">{{ $e->created_at->format('Y.m.d H:i') }}{{ str_starts_with((string) $e->subject, 'order:') ? ' · 주문 '.substr($e->subject, 6) : '' }}</p>
                </div>
                <div class="shrink-0 text-right">
                    <p @class(['num font-bold', 'text-signal' => $e->amount < 0])>{{ ($e->amount > 0 ? '+' : '').number_format($e->amount) }}</p>
                    <p class="num text-xs text-mist">잔액 {{ number_format($e->balance_after) }}</p>
                </div>
            </li>
        @empty
            <li class="py-8 text-center text-mist">아직 내역이 없어요.</li>
        @endforelse
    </ul>
    @if ($entries)<div class="mt-4">{{ $entries->links() }}</div>@endif
@endsection

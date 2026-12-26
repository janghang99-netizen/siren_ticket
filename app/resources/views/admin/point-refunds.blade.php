@extends('layouts.backoffice')
@section('title', '포인트 환급')
@section('eyebrow', '유상 포인트 · 환급 신청 처리')

@section('content')
    @php $rules = ['in_period' => '7일 이내', 'mostly_used' => '대부분 사용', 'fee' => '수수료', 'operator' => '운영사 사정']; @endphp
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm">입금 대기 <b class="num">{{ number_format($waiting['count']) }}</b>건 · <b class="num">{{ number_format($waiting['payout']) }}</b>원</p>
        <a href="{{ route('admin.points.index') }}" class="text-sm font-semibold text-stick">‹ 유상 포인트</a>
    </div>
    <nav class="mb-4 flex flex-wrap gap-1.5 text-xs font-semibold">
        @foreach (['requested' => '입금 대기', 'paid' => '입금 완료', 'rejected' => '반려', 'withdrawn' => '신청 취소'] as $k => $t)
            <a href="{{ route('admin.points.refunds.index', ['status' => $k]) }}" @class(['chip', 'bg-ink text-paper' => $status === $k, 'bg-white ring-1 ring-ink/10' => $status !== $k])>{{ $t }}</a>
        @endforeach
    </nav>
    @error('refund')<p role="alert" class="mb-4 rounded-2xl bg-signal/10 px-4 py-3 text-sm font-semibold text-signal">{{ $message }}</p>@enderror
    @error('memo')<p role="alert" class="mb-4 rounded-2xl bg-signal/10 px-4 py-3 text-sm font-semibold text-signal">{{ $message }}</p>@enderror

    <div class="space-y-3">
        @forelse ($refunds as $r)
            <div class="rounded-3xl bg-white p-5 text-sm ring-1 ring-ink/5">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p><b class="num">{{ $r->request_no }}</b> <span class="num text-xs text-mist">{{ $r->created_at->format('Y.m.d H:i') }}</span></p>
                    <p class="num">{{ number_format($r->amount) }}포인트 − 수수료 {{ number_format($r->fee) }} = <b class="text-lg">{{ number_format($r->payout) }}원</b></p>
                </div>
                <p class="mt-1">{{ $r->member?->name }} <span class="num text-mist">{{ $r->member?->maskedPhone() }}</span>
                    · <a href="{{ route('admin.points.show', $r->account_id) }}" class="row-link">원장</a></p>
                @if ($r->status === 'requested' || $r->status === 'paid')
                    <p class="num mt-1">{{ $r->bank_name }} <b>{{ $r->status === 'requested' ? $r->bank_account : $r->maskedAccount() }}</b> · 예금주 {{ $r->bank_holder }}
                        @if ($r->member && $r->bank_holder !== $r->member->name)<span class="ml-1 font-semibold text-signal">회원 이름과 다름</span>@endif</p>
                @endif
                <p class="num mt-1 text-xs text-mist">
                    @foreach ($r->breakdown ?? [] as $l){{ $l['charged_at'] }} 충전 {{ number_format($l['granted']) }}(사용 {{ number_format($l['spent']) }}) 중 {{ number_format($l['take']) }} · {{ $rules[$l['rule']] ?? $l['rule'] }}{{ $l['fee'] ? ' '.number_format($l['fee']) : '' }}@if (! $loop->last) / @endif @endforeach
                </p>
                @if ($r->status === 'requested')
                    <div class="mt-3 flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.points.refunds.pay', $r) }}" class="flex gap-2" onsubmit="return confirm('{{ number_format($r->payout) }}원을 이 계좌로 입금했나요? 완료로 처리하면 되돌릴 수 없어요.')">
                            @csrf<input name="memo" class="field !py-2 text-xs" placeholder="입금 메모 (이체 일시 등)" maxlength="200">
                            <button class="btn-ink !px-4 !py-2 text-xs">입금 완료</button>
                        </form>
                        <form method="POST" action="{{ route('admin.points.refunds.reject', $r) }}" class="flex gap-2" onsubmit="return confirm('반려하고 포인트를 회원에게 되돌릴까요?')">
                            @csrf<input name="memo" class="field !py-2 text-xs" placeholder="반려 사유 (필수)" maxlength="200" required>
                            <button class="btn-ghost !px-4 !py-2 text-xs">반려</button>
                        </form>
                    </div>
                @else
                    <p class="num mt-2 text-xs text-mist">{{ $r->statusLabel() }} {{ $r->processed_at?->format('Y.m.d H:i') }}{{ $r->memo ? ' · '.$r->memo : '' }}</p>
                @endif
            </div>
        @empty
            <p class="rounded-3xl bg-white p-8 text-center text-sm text-mist ring-1 ring-ink/5">해당하는 신청이 없어요.</p>
        @endforelse
    </div>
    <div class="mt-4">{{ $refunds->links() }}</div>
@endsection

@extends('layouts.fan')
@section('title', '포인트 환급')

@section('content')
    @php $ruleLabel = ['in_period' => '충전 '.$rules['free_days'].'일 이내 (수수료 없음)', 'mostly_used' => '대부분 쓴 충전 건', 'fee' => '수수료', 'operator' => '수수료 없음']; @endphp
    <p class="eyebrow mt-2">내 포인트</p>
    <h1 class="mt-2 text-2xl font-black">포인트 환급</h1>
    <p class="mt-1 text-sm text-mist">남은 포인트를 본인 계좌로 돌려받아요. <a href="{{ route('policy', 'points') }}" class="row-link text-ink">포인트 약관</a></p>

    @if ($pending)
        <div class="mt-5 rounded-3xl bg-white p-5 text-sm ring-1 ring-ink/5">
            <p class="font-bold">처리 중인 신청이 있어요</p>
            <p class="num mt-1 text-mist">{{ $pending->created_at->format('Y.m.d H:i') }} · {{ number_format($pending->amount) }}포인트 → {{ number_format($pending->payout) }}원 · {{ $pending->bank_name }} {{ $pending->maskedAccount() }}</p>
            <form method="POST" action="{{ route('member.points.refund.withdraw', $pending) }}" class="mt-3" onsubmit="return confirm('환급 신청을 취소하고 포인트를 돌려받을까요?')">
                @csrf<button class="btn-ghost !px-4 !py-2 text-sm">신청 취소</button>
            </form>
            @error('refund')<p role="alert" class="mt-2 text-sm text-signal">{{ $message }}</p>@enderror
        </div>
    @elseif ($account && ! $account->isActive())
        <p class="mt-5 rounded-2xl bg-white px-4 py-3 text-sm text-signal ring-1 ring-ink/10">계정을 확인하고 있어 지금은 환급할 수 없어요. 고객센터로 문의해 주세요.</p>
    @elseif (! $quote)
        <p class="mt-5 rounded-2xl bg-white px-4 py-3 text-sm ring-1 ring-ink/10">환급할 포인트가 없어요.</p>
    @else
        <div class="mt-5 rounded-3xl bg-white p-5 text-sm ring-1 ring-ink/5">
            <p class="font-bold">전액을 환급하면</p>
            <dl class="mt-3 space-y-1.5">
                <div class="flex justify-between"><dt class="text-mist">환급할 포인트</dt><dd class="num">{{ number_format($quote['amount']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-mist">환급 수수료</dt><dd class="num text-signal">-{{ number_format($quote['fee']) }}원</dd></div>
                <div class="flex items-baseline justify-between border-t border-ink/10 pt-2"><dt class="font-bold">받는 금액</dt><dd class="num text-xl font-black">{{ number_format($quote['payout']) }}원</dd></div>
            </dl>
            <ul class="mt-3 space-y-1 text-xs text-mist">
                @foreach ($quote['lines'] as $l)
                    <li class="num">{{ $l['charged_at'] }} 충전 {{ number_format($l['granted']) }} 중 {{ number_format($l['take']) }} — {{ $ruleLabel[$l['rule']] }}{{ $l['fee'] ? ' ('.number_format($l['fee']).'원)' : '' }}</li>
                @endforeach
            </ul>
        </div>

        <form method="POST" action="{{ route('member.points.refund') }}" class="mt-4 space-y-3 rounded-3xl bg-white p-5 text-sm ring-1 ring-ink/5">
            @csrf
            <label class="block"><span class="font-semibold">환급할 포인트</span>
                <input name="amount" type="number" min="1" max="{{ $balance }}" value="{{ old('amount', $balance) }}" class="field num mt-1" required>
                <span class="mt-1 block text-xs text-mist">일부만 환급하면 유효기간이 먼저 끝나는 충전 건부터 빠지고, 수수료는 신청할 때 다시 계산해요.</span></label>
            @error('amount')<p role="alert" class="text-sm text-signal">{{ $message }}</p>@enderror
            <label class="block"><span class="font-semibold">은행</span><input name="bank_name" value="{{ old('bank_name') }}" class="field mt-1" maxlength="40" required></label>
            <label class="block"><span class="font-semibold">계좌번호</span><input name="bank_account" inputmode="numeric" autocomplete="off" class="field num mt-1" maxlength="30" required></label>
            @error('bank_account')<p role="alert" class="text-sm text-signal">{{ $message }}</p>@enderror
            <label class="block"><span class="font-semibold">예금주</span><input name="bank_holder" value="{{ old('bank_holder', $member->name) }}" class="field mt-1" maxlength="40" required>
                <span class="mt-1 block text-xs text-mist">본인 명의 계좌만 가능해요.</span></label>
            @if ($member->password)
                <label class="block"><span class="font-semibold">비밀번호 확인</span><input name="password" type="password" autocomplete="current-password" class="field mt-1" required></label>
                @error('password')<p role="alert" class="text-sm text-signal">{{ $message }}</p>@enderror
            @endif
            <label class="flex items-start gap-2"><input type="checkbox" name="agree" value="1" class="mt-0.5" required>
                <span>환급 금액·수수료와 계좌 정보 수집(입금 목적)에 동의해요. 신청하면 그 포인트는 바로 쓸 수 없게 돼요.</span></label>
            @error('agree')<p role="alert" class="text-sm text-signal">{{ $message }}</p>@enderror
            <button class="btn-ink w-full">환급 신청</button>
        </form>
    @endif

    <p class="mt-4 text-center text-sm"><a href="{{ route('member.points') }}" class="row-link">‹ 내 포인트</a></p>
@endsection

@extends('layouts.backoffice')
@section('title', ($account->member?->name ?? '회원 #'.$account->member_id).' · 유상 포인트')
@section('eyebrow', '유상 포인트 계정')

@section('actions')
    <a href="{{ route('admin.points.index') }}" class="btn-ghost !py-2.5 text-sm">← 목록</a>
@endsection

@section('content')
    @php
        $types = ['charge' => '충전', 'spend' => '사용', 'restore' => '취소 복구', 'refund' => '환급', 'refund_revert' => '환급 되돌림', 'expire' => '소멸', 'adjust' => '정정'];
        $lotStatus = ['active' => '사용 가능', 'depleted' => '다 씀', 'expired' => '소멸', 'refunded' => '환급'];
    @endphp
    <div class="mb-5 grid gap-3 sm:grid-cols-3">
        <div class="rounded-3xl bg-white p-5 ring-1 ring-ink/5"><p class="text-xs text-mist">잔액</p><p class="num mt-1 text-2xl font-black">{{ number_format($account->balance) }}<span class="font-sans text-sm">원</span></p><p class="num text-xs text-mist">{{ $account->member?->maskedPhone() }}</p></div>
        <div @class(['rounded-3xl p-5', 'bg-ink text-paper' => $issues === [], 'bg-signal text-white' => $issues !== []])>
            <p class="text-xs opacity-70">원장 검증 (지금 처음부터 다시 계산)</p>
            <p class="mt-1 text-2xl font-black">{{ $issues === [] ? '이상 없음' : '어긋남 '.count($issues).'건' }}</p>
            <p class="text-xs opacity-70">잔액 = 묶음 잔량 합 = 원장 합, 순번·해시 체인</p>
        </div>
        <div class="rounded-3xl bg-white p-5 ring-1 ring-ink/5"><p class="text-xs text-mist">상태</p><p class="mt-1 text-2xl font-black">{{ $account->status === 'frozen' ? '동결' : '정상' }}</p><p class="text-xs text-mist">{{ $account->frozen_reason ?: '원장 '.number_format($account->last_seq).'줄' }}</p></div>
    </div>

    @if ($issues !== [])
        <ul class="mb-6 list-disc space-y-1 rounded-3xl bg-white p-6 pl-10 text-sm text-signal ring-1 ring-ink/5">
            @foreach ($issues as $i)<li>{{ $i }}</li>@endforeach
        </ul>
    @endif

    <h2 class="mb-3 text-lg font-bold">묶음 (충전 건)</h2>
    <div class="mb-6 overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[640px] text-sm">
            <thead class="border-b border-ink/5 text-left text-xs text-mist"><tr><th class="px-5 py-3 font-semibold">출처</th><th class="px-3 py-3 font-semibold">충전</th><th class="px-3 py-3 font-semibold">남은 포인트</th><th class="px-3 py-3 font-semibold">유효기간</th><th class="px-5 py-3 font-semibold">상태</th></tr></thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($lots as $l)
                    <tr><td class="num px-5 py-3 text-xs">{{ $l->origin }}</td><td class="num px-3 py-3">{{ number_format($l->granted) }}</td><td class="num px-3 py-3">{{ number_format($l->remaining) }}</td><td class="num px-3 py-3 text-xs">{{ $l->expires_at?->format('Y.m.d') ?? '없음' }}</td><td class="px-5 py-3 text-xs">{{ $lotStatus[$l->status] ?? $l->status }}</td></tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-8 text-center text-mist">충전한 적이 없어요.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <h2 class="mb-3 text-lg font-bold">원장</h2>
    <div class="overflow-x-auto rounded-3xl bg-white ring-1 ring-ink/5">
        <table class="w-full min-w-[760px] text-sm">
            <thead class="border-b border-ink/5 text-left text-xs text-mist"><tr><th class="px-5 py-3 font-semibold">#</th><th class="px-3 py-3 font-semibold">때</th><th class="px-3 py-3 font-semibold">종류</th><th class="px-3 py-3 font-semibold">금액</th><th class="px-3 py-3 font-semibold">잔액</th><th class="px-3 py-3 font-semibold">대상</th><th class="px-5 py-3 font-semibold">해시</th></tr></thead>
            <tbody class="divide-y divide-ink/5">
                @forelse ($entries as $e)
                    <tr>
                        <td class="num px-5 py-3">{{ $e->seq }}</td>
                        <td class="num px-3 py-3 text-xs">{{ $e->created_at->format('Y.m.d H:i') }}</td>
                        <td class="px-3 py-3">{{ $types[$e->type] ?? $e->type }}</td>
                        <td @class(['num px-3 py-3 font-semibold', 'text-signal' => $e->amount < 0])>{{ ($e->amount > 0 ? '+' : '').number_format($e->amount) }}</td>
                        <td class="num px-3 py-3">{{ number_format($e->balance_after) }}</td>
                        <td class="num px-3 py-3 text-xs">{{ $e->subject }}{{ $e->reason ? ' · '.$e->reason : '' }}</td>
                        <td class="num px-5 py-3 text-[11px]" title="{{ $e->row_hash }}">{{ substr($e->row_hash, 0, 12) }}…</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-5 py-8 text-center text-mist">기록이 없어요.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $entries->links() }}</div>
@endsection

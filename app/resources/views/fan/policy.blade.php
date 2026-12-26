@extends('layouts.fan')
@php($titles = ['terms' => '이용약관', 'privacy' => '개인정보 처리방침', 'finance' => '전자금융거래 이용약관', 'refund' => '취소 · 환불 규정', 'points' => '포인트 이용약관'])
@section('title', $titles[$doc])

@section('content')
    <nav class="mt-2 flex flex-wrap gap-1.5 text-xs font-semibold" aria-label="약관">
        @foreach ($titles as $k => $t)
            <a href="{{ route('policy', $k) }}" @class(['chip', 'bg-ink text-paper' => $doc === $k, 'bg-white ring-1 ring-ink/10' => $doc !== $k])>{{ $t }}</a>
        @endforeach
    </nav>
    <h1 class="mt-5 text-2xl font-black">{{ $titles[$doc] }}</h1>
    <p class="mt-1 text-xs text-mist">시행 2026-11-15 · 개발용 초안 — 실서비스 전 법무 검토 필요</p>

    <article class="mt-6 space-y-5 rounded-3xl bg-white p-5 text-sm leading-relaxed ring-1 ring-ink/5">
        @switch($doc)
            @case('terms')
                <section><h2 class="font-bold">제1조 (회사의 지위)</h2>
                    <p class="mt-1">회사는 <b>공연 좌석 티켓</b>을 직접 판매하며, <b>공연장 매장 상품</b>에 대해서는 통신판매중개자로서 거래 당사자가 아닙니다. 매장 상품의 정보·품질·수령에 관한 책임은 각 판매자(입점업체)에게 있으며, 판매자 정보는 매장 화면 하단에서 확인할 수 있습니다.</p></section>
                <section><h2 class="font-bold">제2조 (주문과 수령)</h2>
                    <p class="mt-1">매장 상품은 배송 없이 공연장 매장에서 픽업번호로 직접 수령합니다. 주문 가능 수량은 매장의 시간대별 처리량에 따라 마감될 수 있습니다.</p></section>
                <section><h2 class="font-bold">제3조 (주류)</h2>
                    <p class="mt-1">주류는 만 19세 이상만 주문할 수 있고, 수령 시 실물 신분증으로 나이를 확인합니다. 확인되지 않으면 주류를 받을 수 없으며 해당 주문은 환불됩니다.</p></section>
                <section><h2 class="font-bold">제4조 (입점 판매자)</h2>
                    <p class="mt-1">판매자는 판매금액의 일정 비율(기본 8.5%, 부가세 별도)을 수수료로 내며, 수령완료된 주문을 기준으로 정해진 주기에 정산받습니다. 취소·환불된 주문에는 수수료가 없고, 정산 후 환불된 금액은 다음 정산에서 공제됩니다. 판매자는 정산서 발행일부터 30일 안에 이의를 제기할 수 있습니다.</p></section>
                @break
            @case('privacy')
                <section><h2 class="font-bold">수집 항목 · 목적</h2>
                    <p class="mt-1">예매자 이름·휴대폰 번호(티켓 발권·본인 확인·공연 변경 안내), 매장 주문 시 휴대폰 번호(주문 안내). 포인트 환급을 신청하면 은행·계좌번호·예금주(환급금 입금) — 계좌번호는 암호화해 보관하고, 신청을 취소하거나 반려되면 바로 지웁니다.</p></section>
                <section><h2 class="font-bold">제공 · 위탁</h2>
                    <p class="mt-1">매장 주문 이행을 위해 판매자에게 픽업번호·주문 상품·좌석 정보를 제공합니다. 휴대폰 번호는 가려서 표시합니다. 결제는 결제대행사에 위탁합니다.</p></section>
                <section><h2 class="font-bold">보유 기간</h2>
                    <p class="mt-1">전자상거래법에 따라 계약·청약철회 기록 5년, 대금결제·재화 공급 기록 5년, 소비자 불만·분쟁 처리 기록 3년 보관 후 파기합니다.</p></section>
                @break
            @case('finance')
                <section><h2 class="font-bold">결제</h2>
                    <p class="mt-1">결제는 결제대행사를 통해 이루어지며, 회사는 카드번호 등 결제 정보를 저장하지 않습니다.</p></section>
                <section><h2 class="font-bold">오류 정정</h2>
                    <p class="mt-1">결제에 오류가 있으면 고객센터로 정정을 요청할 수 있으며, 회사는 2주 안에 조사·처리 결과를 알립니다.</p></section>
                @break
            @default
                <section><h2 class="font-bold">좌석 티켓 (회사 직접 판매)</h2>
                    <table class="mt-2 w-full text-left">
                        <thead class="text-xs text-mist"><tr><th class="py-1">취소 시점</th><th class="py-1 text-right">취소 수수료</th></tr></thead>
                        <tbody class="divide-y divide-ink/5">
                            <tr><td class="py-1.5">관람일 10일 전까지</td><td class="py-1.5 text-right">없음</td></tr>
                            <tr><td class="py-1.5">관람일 9~7일 전</td><td class="py-1.5 text-right">티켓 금액의 10%</td></tr>
                            <tr><td class="py-1.5">관람일 6~3일 전</td><td class="py-1.5 text-right">20%</td></tr>
                            <tr><td class="py-1.5">관람일 2~1일 전</td><td class="py-1.5 text-right">30%</td></tr>
                            <tr><td class="py-1.5">관람 당일</td><td class="py-1.5 text-right">취소 불가</td></tr>
                        </tbody>
                    </table>
                    <p class="mt-2 text-mist">공연이 취소되거나 회사 사정으로 취소하는 경우 전액 환불합니다.</p></section>
                <section><h2 class="font-bold">매장 주문</h2>
                    <p class="mt-1">매장이 준비를 시작하기 전(결제완료 상태)에는 앱에서 바로 취소할 수 있고 전액 환불됩니다. 준비가 시작된 뒤에는 매장에 문의해 주세요. 판매자는 상품 하자 등 정당한 사유가 있는 취소 요청을 거부할 수 없습니다.</p></section>
                @break
            @case('points')
                @php($pc = config('siren.points'))
                @php($rf = $pc['refund'])
                <section><h2 class="font-bold">제1조 (포인트)</h2>
                    <p class="mt-1">포인트는 회원이 돈을 내고 충전해 이 사이트 안에서 결제에 쓰는 수단입니다. <b>1포인트는 1원</b>이며 이자가 붙지 않습니다. 쿠폰·마일리지(무상 혜택)와는 따로 관리합니다.</p></section>
                <section><h2 class="font-bold">제2조 (쓸 수 있는 곳)</h2>
                    <p class="mt-1">이 사이트의 매장 주문과 공연 티켓 결제에 쓸 수 있습니다. 쿠폰·마일리지를 먼저 적용한 뒤 남은 결제 금액 안에서 쓰며, 유효기간이 먼저 끝나는 충전 건부터 차감합니다. 다른 사이트·오프라인에서는 쓸 수 없습니다.</p></section>
                <section><h2 class="font-bold">제3조 (양도·교환 금지)</h2>
                    <p class="mt-1">포인트는 다른 회원에게 주거나 팔 수 없고, 제6조의 환급 외에는 현금이나 다른 재산으로 바꿀 수 없습니다.</p></section>
                <section><h2 class="font-bold">제4조 (보유 한도와 유효기간)</h2>
                    <p class="mt-1">회원 한 명이 보유할 수 있는 포인트는 <b class="num">{{ number_format($pc['hold_cap']) }}</b>포인트까지입니다. 유효기간은 <b>충전한 날부터 {{ $pc['valid_years'] }}년</b>이며, 지난 포인트는 소멸합니다. 충전 건별 유효기간은 내 포인트 화면에서 볼 수 있습니다.</p></section>
                <section><h2 class="font-bold">제5조 (주문·예매 취소)</h2>
                    <p class="mt-1">포인트로 결제한 주문·예매가 취소되면 쓴 포인트를 원래 충전 건으로 돌려드립니다. 티켓 취소 수수료가 있으면 카드 등으로 결제한 금액에서 먼저 빼고, 모자란 만큼만 포인트에서 뺍니다. 돌려받는 충전 건의 유효기간이 이미 지났으면 돌려받은 날부터 {{ $pc['restore_grace_days'] }}일 동안 쓸 수 있습니다. 양도한 티켓이 취소되면 처음 결제한 회원에게 돌아갑니다.</p></section>
                <section><h2 class="font-bold">제6조 (환급)</h2>
                    <p class="mt-1">남은 포인트는 내 포인트 화면에서 본인 명의 계좌로 환급을 신청할 수 있습니다. 환급 수수료는 충전 건마다 아래와 같이 계산합니다.</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        <li>충전한 날부터 <b>{{ $rf['free_days'] }}일 이내</b>인 충전 건: 남은 금액을 수수료 없이 전액</li>
                        <li>그 충전 건의 <b>{{ $rf['free_used_percent'] }}% 이상</b>({{ number_format($rf['small_amount']) }}포인트 이하 충전 건은 {{ $rf['free_used_percent_small'] }}% 이상)을 쓴 경우: 남은 금액을 수수료 없이 전액</li>
                        <li>그 밖의 경우: 환급하는 금액의 <b>{{ $rf['fee_percent'] }}%</b>({{ number_format($rf['large_amount']) }}포인트를 넘는 충전 건은 <b>{{ $rf['fee_percent_large'] }}%</b>, 10원 미만 버림)를 수수료로 빼고 환급</li>
                    </ul>
                    <p class="mt-2">신청한 포인트는 바로 사용이 멈추며, 회사는 신청일부터 <b>{{ $rf['payout_business_days'] }}영업일 이내</b>에 입금합니다. 입금 전에는 신청을 취소할 수 있고, 취소하거나 반려되면 포인트를 그대로 돌려드립니다. 환급으로 뺀 금액은 위의 ‘쓴 금액’에 넣지 않습니다.</p></section>
                <section><h2 class="font-bold">제7조 (회사 사정에 의한 환급)</h2>
                    <p class="mt-1">회사가 포인트 서비스를 끝내거나, 회사의 사정·시스템 결함으로 포인트를 쓸 수 없게 된 경우, 회원에게 불리하게 쓸 수 있는 곳을 줄이거나 이용 조건을 바꾸는 경우에는 남은 포인트를 <b>수수료 없이 전액</b> 환급합니다.</p></section>
                <section><h2 class="font-bold">제8조 (이용 제한)</h2>
                    <p class="mt-1">도용·부정 결제가 의심되면 회사는 확인이 끝날 때까지 그 계정의 포인트 사용과 환급을 멈출 수 있습니다. 이 기간에는 포인트가 소멸하지 않습니다.</p></section>
                <section><h2 class="font-bold">제9조 (기록)</h2>
                    <p class="mt-1">충전·사용·취소·환급·소멸은 모두 고칠 수 없는 원장에 순서대로 기록하며, 회원은 내 포인트 화면에서 자신의 내역을 볼 수 있습니다. 환급을 위해 받은 계좌 정보는 암호화해 보관하고 입금 목적으로만 씁니다.</p></section>
                @break
        @endswitch
    </article>
@endsection

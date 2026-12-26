@extends('layouts.fan')
@section('title', '내 티켓')
@section('tab', 'tickets')

@php($days = ['일', '월', '화', '수', '목', '금', '토'])

@section('content')
    <h1 class="mt-2 text-2xl font-black">내 티켓</h1>

    @if (session('just_bought'))
        <p role="status" class="mt-4 rounded-2xl bg-white/80 px-4 py-3 text-sm font-bold ring-1 ring-ink/10 animate-rise">
            {{ session('just_bought') }}장 예매했어요. 공연 날 입구에서 이 화면을 보여 주세요.
        </p>
    @endif

    @forelse ($tickets as $t)
        <article class="stub mt-5 shadow-sm animate-rise" style="--cut: 196px; animation-delay: {{ $loop->index * 60 }}ms">
            <div class="fandom-gradient h-[196px] overflow-hidden rounded-t-[18px] px-5 pt-5 text-white" style="--theme: {{ $t->event->theme_color }}">
                <p class="eyebrow !text-paper/60">{{ $t->event->venue }} · {{ $t->section->tier }}석</p>
                <h2 class="mt-2 truncate text-2xl font-black">{{ $t->event->artist }}</h2>
                <p class="num mt-1 text-sm text-paper/80">{{ $t->event->starts_at->format('Y.m.d') }} {{ $days[$t->event->starts_at->dayOfWeek] }} {{ $t->event->starts_at->format('H:i') }}</p>
                <div class="mt-5 flex items-end gap-4">
                    @foreach ([['구역', $t->section->code], ['열', $t->rowName()], ['번', $t->seat_no]] as [$label, $value])
                        <div>
                            <p class="text-[11px] font-semibold text-paper/60">{{ $label }}</p>
                            <p class="num text-[34px] font-black leading-none">{{ $value }}</p>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="px-5 pb-5 pt-6">
                <div class="flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs text-mist">티켓 번호</p>
                        <p class="num truncate text-base font-bold tracking-wider">{{ $t->ticket_no }}</p>
                    </div>
                    @if ($t->status === 'used')
                        <span class="chip bg-ink/10 text-ink">입장 완료</span>
                    @elseif ($t->status === 'cancelled')
                        <span class="chip bg-signal/10 text-signal">취소</span>
                    @else
                        <span class="chip bg-stick/10 text-stick">입장 전</span>
                    @endif
                </div>
                @if ($t->wasTransferred())
                    <p class="mt-2 text-xs font-semibold text-mist">양도받은 티켓이에요.</p>
                @endif
                {{-- NFT 티켓 + 30초마다 바뀌는 입장 코드 (캡처로는 입장 불가) --}}
                @if ($t->token)
                    @include('partials.ticket-chain', ['tk' => $t->token, 'received' => $t->wasTransferred()])
                    @if ($t->status === 'paid' && auth('member')->id() === $t->member_id)
                        {{-- 입장 QR: 25초마다 새 코드(30초 유효) · 검표원 휴대폰 카메라로 찍는다 · 열어 둔 동안 화면이 꺼지지 않게 --}}
                        <div class="theme-keep mt-3 rounded-2xl bg-ink p-4 text-center text-paper"
                             x-data="{ code: '', svg: '', left: 25, total: 25, show: false, used: false, failed: false, timer: null, lock: null,
                                 async load() {
                                     try {
                                         const r = await api('{{ route('tickets.entry-code', $t) }}');
                                         this.failed = false;
                                         if (!r.code) { this.used = r.status === 'used'; this.stop(); return }
                                         this.code = r.code; this.svg = await qrSvg(r.code); this.left = this.total = r.refresh;
                                     } catch (e) { this.failed = true; this.left = 5 }
                                 },
                                 async open() {
                                     this.show = true; await this.load();
                                     this.timer = setInterval(() => { if (--this.left <= 0) this.load() }, 1000);
                                     try { this.lock = await navigator.wakeLock?.request('screen') } catch (e) {}
                                 },
                                 stop() { clearInterval(this.timer); this.lock?.release?.(); this.lock = null },
                                 close() { this.show = false; this.stop() } }"
                             @visibilitychange.document="if (show && !document.hidden) { load(); try { navigator.wakeLock?.request('screen').then(l => lock = l) } catch (e) {} }">
                            <button type="button" x-show="!show" @click="open()" class="flex w-full items-center justify-center gap-2 py-1 text-sm font-bold">
                                <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 20h4v-3"/></svg>
                                입장 QR 보기 (공연장 입구에서)
                            </button>
                            <div x-show="show" x-cloak>
                                <template x-if="used">
                                    <p class="py-6 text-lg font-black">입장 완료된 티켓이에요</p>
                                </template>
                                <template x-if="!used">
                                    <div>
                                        <p class="text-[12px] font-semibold text-paper/70">검표원에게 이 QR을 보여 주세요</p>
                                        <div class="relative mx-auto mt-3 aspect-square w-full max-w-[260px] rounded-2xl p-4" style="background:#fff">
                                            <div x-show="svg" x-html="svg" class="h-full w-full [&>svg]:h-full [&>svg]:w-full" role="img" aria-label="입장 QR 코드"></div>
                                            <p x-show="!svg" class="grid h-full place-items-center text-sm font-bold" style="color:#17132B">불러오는 중…</p>
                                        </div>
                                        <div class="mx-auto mt-3 h-1 w-full max-w-[260px] overflow-hidden rounded-full bg-paper/15">
                                            <div class="h-full rounded-full bg-pick transition-[width] duration-1000 ease-linear" :style="`width:${Math.max(0, left / total * 100)}%`"></div>
                                        </div>
                                        <p class="mt-2 text-[11px] text-paper/60" x-show="!failed"><span class="num" x-text="left"></span>초 뒤 새 QR로 바뀌어요 · 캡처한 화면은 통과하지 못해요</p>
                                        <p class="mt-2 text-[11px] font-bold text-signal" x-show="failed" x-cloak>인터넷 연결이 약해요. 잠시 뒤 다시 받아 올게요.</p>
                                        <p class="mt-1 text-[11px] text-paper/45">화면 밝기를 올리면 더 빨리 찍혀요</p>
                                        <details class="mt-2 text-[11px] text-paper/50">
                                            <summary class="cursor-pointer">QR이 안 찍힐 때 (코드 보기)</summary>
                                            <p class="num mt-1 break-all font-bold text-paper/80" x-text="code"></p>
                                        </details>
                                    </div>
                                </template>
                                <button type="button" @click="close()" class="mt-3 text-[12px] font-semibold text-paper/60 underline underline-offset-2">닫기</button>
                            </div>
                        </div>
                    @endif
                @endif

                @if ($t->status === 'cancelled')
                    <p class="mt-4 rounded-2xl bg-paper px-4 py-3 text-sm">
                        <b>예매 취소됨</b> <span class="num text-xs text-mist">{{ $t->cancelled_at?->format('m.d H:i') }}</span><br>
                        <span class="text-mist">취소 수수료 <span class="num">{{ number_format($t->cancel_fee) }}</span>원 · 환불 <b class="num text-ink">{{ number_format($t->refund_amount) }}</b>원@if ($t->point_refunded) · 포인트 <b class="num text-ink">{{ number_format($t->point_refunded) }}</b> 환원@endif</span>
                    </p>
                @else
                    <a href="{{ route('stores.index', [$t->event, 'ticket' => $t->ticket_no]) }}" class="btn-stick mt-4 w-full">
                        이 좌석으로 매장 주문하기
                    </a>
                @endif
                @if ($t->status === 'paid' && auth('member')->id() === $t->member_id && $transferBlocked->has($t->id))
                    @if ($transferBlocked[$t->id] === null)
                        {{-- 티켓 양도 (운영사 경유): 받는 분 확인 → 양도. 기존 NFT 는 소각되고 받는 분 지갑에 새로 발행된다 --}}
                        <div class="mt-3 rounded-2xl bg-paper px-4 py-3"
                             x-data="{ open: false, to: '', name: '', err: '', busy: false,
                                 async check() {
                                     this.err = ''; this.name = '';
                                     if (!this.to.trim()) { this.err = '받는 분의 휴대폰 번호나 이메일을 적어 주세요.'; return }
                                     this.busy = true;
                                     try { this.name = (await api('{{ route('tickets.transfer.check', $t) }}', 'POST', { to: this.to })).name }
                                     catch (e) { this.err = e.message }
                                     this.busy = false;
                                 } }">
                            <button type="button" @click="open = !open" :aria-expanded="open" class="flex w-full items-center justify-between text-sm font-bold">
                                <span>티켓 양도하기</span>
                                <span class="text-xs font-semibold text-mist" x-text="open ? '닫기' : '다른 회원에게 선물'"></span>
                            </button>
                            <div x-show="open" x-cloak class="mt-3">
                                <ul class="list-disc space-y-0.5 pl-4 text-xs text-mist">
                                    <li>받는 분도 SIREN 회원이어야 해요.</li>
                                    <li>양도하면 되돌릴 수 없고, 받은 분은 다시 양도하거나 취소할 수 없어요.</li>
                                    <li>돈을 받고 파는 것은 안 돼요. 공연이 취소되면 결제한 분께 환불돼요.</li>
                                </ul>
                                <label for="to-{{ $t->id }}" class="mt-3 block text-xs font-semibold">받는 분 휴대폰 번호 또는 이메일</label>
                                <div class="mt-1 flex gap-2">
                                    <input id="to-{{ $t->id }}" x-model="to" @input="name = ''; err = ''" @keydown.enter.prevent="check()" class="field num min-w-0 flex-1" placeholder="010-1234-5678" autocomplete="off">
                                    <button type="button" @click="check()" :disabled="busy" class="btn-ghost shrink-0" x-text="busy ? '확인 중…' : '받는 분 확인'"></button>
                                </div>
                                <p x-show="err" x-cloak x-text="err" role="alert" class="mt-2 text-xs font-bold text-signal"></p>
                                <form x-show="name" x-cloak method="POST" action="{{ route('tickets.transfer', $t) }}" class="mt-3 rounded-xl bg-white px-3 py-3 ring-1 ring-ink/10">
                                    @csrf
                                    <input type="hidden" name="to" :value="to">
                                    <p class="text-sm"><b x-text="name"></b>님께 <b>{{ $t->seatLabel() }}</b> 티켓을 양도할까요?</p>
                                    <p class="mt-1 text-xs text-mist">이름이 맞는지 꼭 확인해 주세요. 양도하면 내 티켓에서 사라져요.</p>
                                    <button class="btn-ink mt-3 w-full">양도하기</button>
                                </form>
                            </div>
                        </div>
                    @elseif ($t->wasTransferred())
                        <p class="mt-3 text-center text-xs text-mist">{{ $transferBlocked[$t->id] }}</p>
                    @endif
                @endif
                @if ($t->status === 'paid' && $t->wasTransferred())
                    <p class="mt-3 text-center text-xs text-mist">양도받은 티켓은 취소할 수 없어요. 공연이 취소되면 결제한 분께 환불돼요.</p>
                @elseif ($t->status === 'paid')
                    @php($rate = $t->cancelFeeRate())
                    @if ($rate === null)
                        <p class="mt-3 text-center text-xs text-mist">공연 당일에는 예매를 취소할 수 없어요.</p>
                    @else
                        @php($fee = (int) (floor($t->price * $rate / 100 / 10) * 10))
                        <form method="POST" action="{{ route('tickets.cancel', $t) }}" class="mt-3 text-center"
                              onsubmit="return confirm('{{ $t->seatLabel() }} 예매를 취소할까요?\n취소 수수료 {{ number_format($fee) }}원을 빼고 {{ number_format(max(0, $t->paid_amount - $fee)) }}원이 환불돼요.{{ $t->point_used ? '\n포인트 '.number_format(max(0, $t->point_used - max(0, $fee - $t->paid_amount))).'은 포인트로 돌려드려요.' : '' }}{{ $t->mileage_used ? '\n쓴 마일리지는 돌려드려요.' : '' }}')">
                            @csrf
                            <button class="text-xs font-semibold text-mist underline-offset-4 hover:text-signal hover:underline">
                                예매 취소 · {{ $rate ? '수수료 '.$rate.'% ('.number_format($fee).'원)' : '수수료 없음' }}
                            </button>
                        </form>
                    @endif
                @endif
            </div>
        </article>
    @empty
        <div class="mt-8 rounded-3xl bg-white px-5 py-8 text-center ring-1 ring-ink/5">
            <p class="text-lg font-bold">아직 티켓이 없어요</p>
            <p class="mt-1 text-sm text-mist">{{ auth('member')->check() ? '예매한 티켓은 여기에 모두 보여요.' : '로그인하면 어느 기기에서든 내 티켓을 볼 수 있어요.' }}</p>
            <a href="{{ route('home') }}" class="btn-ink mt-5">공연 보러 가기</a>
        </div>
    @endforelse

    @if ($given->isNotEmpty())
        <section class="mt-10">
            <h2 class="text-lg font-black">양도한 티켓</h2>
            <ul class="mt-3 divide-y divide-ink/5 rounded-3xl bg-white px-5 ring-1 ring-ink/5">
                @foreach ($given as $g)
                    <li class="flex items-center justify-between gap-3 py-3 text-sm">
                        <span class="min-w-0">
                            <b class="block truncate">{{ $g->ticket->event->artist }} · {{ $g->ticket->seatLabel() }}</b>
                            <span class="num text-xs text-mist">{{ $g->ticket->event->starts_at->format('Y.m.d H:i') }}</span>
                        </span>
                        <span class="shrink-0 text-right text-xs text-mist">
                            {{ $g->toMember->maskedName() }}님께<br><span class="num">{{ $g->created_at->format('m.d H:i') }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @guest('member')
        <div class="mt-10 flex gap-2">
            <a href="{{ route('member.login', ['return' => route('tickets', absolute: false)]) }}" class="btn-ink flex-1">로그인하고 내 티켓 보기</a>
            <a href="{{ route('member.signup') }}" class="btn-ghost">회원가입</a>
        </div>
    @endguest
@endsection

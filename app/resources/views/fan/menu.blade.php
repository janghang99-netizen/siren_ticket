@extends('layouts.fan')
@section('title', $store->name)
@section('tab', 'order')
@if ($event) @section('theme', $event->theme_color) @endif

@php($slotNames = ['pre' => '공연 전', 'intermission' => '인터미션', 'post' => '공연 후'])
@php($menu = $store->products->map(fn ($p) => [
    'id' => $p->id, 'name' => $p->name, 'price' => $p->price, 'alcohol' => $p->is_alcohol,
    'cat' => $p->categoryName(), 'img' => $p->imageUrl(), 'desc' => $p->description, 'origin' => $p->origin, 'allergens' => $p->allergens,
    'soldOut' => $p->isSoldOut(),
    'options' => $p->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'extra' => $o->extra_price, 'soldOut' => $o->stock !== null && $o->stock <= 0])->values(),
])->values())
@php($slotData = $slots->map(fn ($s) => ['id' => $s->id, 'name' => $slotNames[$s->slot], 'left' => $s->remaining(), 'open' => $s->isOpen()])->values())
@php($couponData = $myCoupons->map(fn ($i) => [
    'id' => $i->id, 'label' => $i->coupon->benefitLabel(), 'kind' => $i->coupon->kind, 'value' => $i->coupon->value,
    'max' => $i->coupon->max_discount, 'min' => $i->coupon->min_amount, 'product' => $i->coupon->product_id,
])->values())
@php($mileageMin = (int) \App\Models\Setting::get('mileage_min_use'))
@php($mileageRate = (int) \App\Models\Setting::get('mileage_use_max_rate'))

@section('header-action')
    <a href="{{ $event ? route('stores.index', $event) : route('shop.index') }}" class="text-sm font-semibold text-stick">매장 목록</a>
@endsection

@section('content')
<div x-data="{
        menu: @js($menu),
        slots: @js($slotData),
        slotId: @js(optional($slots->first(fn ($s) => $s->isOpen()))->id),
        dine: '포장',
        cart: [],
        other: null,   // 다른 매장 장바구니 {store, url, count}
        storeId: {{ $store->id }}, storeName: @js($store->name), here: location.pathname,
        busy: false,
        error: '',
        agree: false,
        adult: false,
        coupons: @js($couponData),
        couponId: '',
        balance: {{ (int) ($customer?->mileage_balance ?? 0) }},
        mileage: 0,
        pointBalance: {{ (int) ($pointBalance ?? 0) }},
        point: 0,
        init() {
            // 장바구니는 매장 화면을 벗어나도 남는다. 묶음결제는 같은 매장 상품끼리만 — 다른 매장 장바구니가 있으면 알려 준다
            let saved = null;
            try { saved = JSON.parse(localStorage.getItem('siren_cart') || 'null') } catch (e) {}
            if (saved && saved.items && saved.items.length) {
                if (saved.store_id === this.storeId) {
                    // 지금 메뉴 기준으로 다시 맞춘다 (빠진 상품·바뀐 가격)
                    this.cart = saved.items.map(l => {
                        const p = this.menu.find(p => p.id === l.product_id); if (!p || p.soldOut) return null;
                        const o = l.option_id ? p.options.find(o => o.id === l.option_id) : null;
                        if (l.option_id && (!o || o.soldOut)) return null;
                        return { ...l, unit: p.price + (o ? o.extra : 0) };
                    }).filter(Boolean);
                } else {
                    this.other = { store: saved.store_name, url: saved.url, count: saved.items.reduce((a, l) => a + l.qty, 0) };
                }
            }
            this.$watch('cart', () => this.save());
        },
        save() {
            try {
                if (this.cart.length) localStorage.setItem('siren_cart', JSON.stringify({ store_id: this.storeId, store_name: this.storeName, url: this.here, items: this.cart }));
                else if (!this.other) localStorage.removeItem('siren_cart');
            } catch (e) {}
        },
        clearOther() { this.other = null; try { localStorage.removeItem('siren_cart') } catch (e) {} },
        get groups() {
            const m = new Map();
            this.menu.forEach(p => { if (!m.has(p.cat)) m.set(p.cat, []); m.get(p.cat).push(p) });
            return [...m].map(([name, items]) => ({ name, items }));
        },
        get coupon() { return this.coupons.find(c => c.id == this.couponId) },
        get discount() {
            const c = this.coupon; if (!c || this.total < c.min) return 0;
            let d = c.kind === 'fixed' ? c.value
                : c.kind === 'percent' ? Math.floor(this.total * c.value / 1000) * 10
                : (this.cart.find(l => l.product_id === c.product) ? this.menu.find(p => p.id === c.product).price : 0);
            if (c.max) d = Math.min(d, c.max);
            return Math.min(d, this.total);
        },
        get mileageCap() { return Math.min(this.balance, Math.floor((this.total - this.discount) * {{ $mileageRate }} / 100)) },
        get mileageUse() { const m = Math.min(Number(this.mileage) || 0, this.mileageCap); return m >= {{ $mileageMin }} ? m : 0 },
        get pointUse() { return Math.max(0, Math.min(Math.floor(Number(this.point) || 0), this.pointBalance, this.total - this.discount - this.mileageUse)) },
        get pay() { return this.total - this.discount - this.mileageUse - this.pointUse },
        add(p, optionId = null) {
            if (this.other) {
                if (!confirm('장바구니에 ' + this.other.store + ' 상품 ' + this.other.count + '개가 있어요. \n묶음결제는 같은 매장 상품끼리만 할 수 있어요. 비우고 이 매장 상품을 담을까요?')) return;
                this.clearOther();
            }
            const o = p.options.find(o => o.id === optionId);
            const key = p.id + ':' + (optionId ?? '');
            const line = this.cart.find(l => l.key === key);
            if (line) line.qty++;
            else this.cart.push({ key, product_id: p.id, option_id: optionId, alcohol: p.alcohol, name: p.name + (o ? ' · ' + o.name : ''), unit: p.price + (o ? o.extra : 0), qty: 1 });
        },
        get hasAlcohol() { return this.cart.some(l => l.alcohol) },
        get ready() { return this.agree && (!this.hasAlcohol || this.adult) },
        dec(line) { line.qty--; if (!line.qty) this.cart = this.cart.filter(l => l !== line) },
        get count() { return this.cart.reduce((a, l) => a + l.qty, 0) },
        get total() { return this.cart.reduce((a, l) => a + l.qty * l.unit, 0) },
        async order() {
            this.busy = true; this.error = '';
            try {
                const res = await api('{{ $event ? route('stores.order', [$event, $store]) : route('shop.order', $store) }}', 'POST', {
                    slot_id: this.slotId,
                    agree_terms: this.agree,
                    adult_confirmed: this.adult,
                    coupon_issue_id: this.discount ? this.couponId : null,
                    mileage_use: this.mileageUse,
                    point_use: this.pointUse,
                    items: this.cart.map(l => ({ product_id: l.product_id, option_id: l.option_id, qty: l.qty, dine_option: this.dine })),
                });
                try { localStorage.removeItem('siren_cart') } catch (e) {}
                location.href = res.pay_url;
            } catch (e) { this.error = e.message; this.busy = false }
        },
     }">

    <h1 class="mt-2 text-2xl font-black">{{ $store->name }}</h1>
    @if ($event?->venue ?? $store->area)
        <p class="mt-1 text-sm text-mist">{{ $event?->venue ?? $store->area }}</p>
    @endif
    @unless ($event)
        @if (! $store->is_open)
            <p class="mt-3 inline-block rounded-full bg-ink/10 px-3 py-1 text-xs font-semibold">준비중 — 지금은 주문을 받지 않아요</p>
        @endif
        @if ($store->address || $store->hours || $store->holidays)
            <dl class="mt-3 space-y-1 text-sm text-ink/70">
                @if ($store->address)<div class="flex gap-2"><dt class="w-12 shrink-0 text-mist">주소</dt><dd>{{ $store->address }}</dd></div>@endif
                @if ($store->hours)<div class="flex gap-2"><dt class="w-12 shrink-0 text-mist">영업</dt><dd>{{ $store->hours }}</dd></div>@endif
                @if ($store->holidays)<div class="flex gap-2"><dt class="w-12 shrink-0 text-mist">휴무</dt><dd>{{ $store->holidays }}</dd></div>@endif
            </dl>
        @endif
    @endunless
    @if ($ticket)
        <p class="mt-1 text-sm text-mist"><b class="text-ink">{{ $ticket->seatLabel() }}</b> 티켓으로 주문해요</p>
    @endif

    {{-- 혜택: 스탬프 · 받을 수 있는 쿠폰 · 마일리지 --}}
    <section class="mt-6 rounded-3xl bg-white p-4 text-sm ring-1 ring-ink/5" aria-label="혜택">
        @if ($customer)
            <div class="flex items-center justify-between gap-3">
                <p>마일리지 <b class="num">{{ number_format($customer->mileage_balance) }}</b>원 · 쿠폰 <b class="num">{{ $myCoupons->count() }}</b>장</p>
                <a href="{{ route('benefits') }}" class="text-xs font-semibold text-stick">내 혜택</a>
            </div>
        @else
            <a href="{{ route('benefits', ['return' => request()->getRequestUri()]) }}" class="flex items-center justify-between gap-3">
                <span>휴대폰 인증하고 <b>쿠폰·마일리지</b> 쓰기</span><span class="text-xs font-semibold text-stick">인증 →</span>
            </a>
        @endif
        @if ($stamp)
            <p class="mt-2 text-xs text-mist">스탬프 {{ $stamp->need_count }}개를 모으면 {{ $stamp->rewardCoupon?->benefitLabel() ?? '보상' }}
                @if ($stampCount !== null) · 지금 <b class="num text-ink">{{ max(0, $stampCount) }}</b>개 @endif</p>
        @endif
        @foreach ($freeCoupons as $c)
            <form method="POST" action="{{ route('benefits.claim', $c) }}" class="mt-2 flex items-center justify-between gap-3 rounded-2xl bg-paper px-3 py-2">
                @csrf
                <span class="min-w-0 truncate"><b>{{ $c->benefitLabel() }}</b> <span class="text-xs text-mist">{{ $c->name }}</span></span>
                <button class="btn-ink shrink-0 !px-3 !py-1.5 text-xs" @disabled(! $customer)>받기</button>
            </form>
        @endforeach
    </section>

    {{-- 주문 시간대: 매장 처리량만큼만 받는다 (카운트·시간 중 먼저 오는 쪽으로 마감) --}}
    @if ($event)
    <fieldset class="mt-6">
        <legend class="label">언제 받으세요?</legend>
        <div class="grid grid-cols-3 gap-2">
            <template x-for="s in slots" :key="s.id">
                <button type="button" @click="s.open && (slotId = s.id)" :disabled="!s.open" :aria-pressed="slotId === s.id"
                        class="rounded-2xl px-3 py-3 text-left ring-1 transition disabled:opacity-40"
                        :class="slotId === s.id ? 'bg-ink text-paper ring-ink' : 'bg-white ring-ink/10'">
                    <span class="block text-sm font-bold" x-text="s.name"></span>
                    <span class="num mt-0.5 block text-xs" :class="slotId === s.id ? 'text-paper/70' : 'text-mist'"
                          x-text="s.open ? won(s.left) + '건 남음' : '마감'"></span>
                </button>
            </template>
        </div>
        <p x-show="!slots.some(s => s.open)" class="mt-2 text-sm font-semibold text-signal">오늘 이 매장의 미리 주문이 모두 마감됐어요.</p>
    </fieldset>
    @endif

    {{-- 다른 매장 장바구니: 묶음결제는 같은 매장끼리만 --}}
    <div x-show="other" x-cloak class="mt-6 rounded-2xl bg-signal/10 px-4 py-3 text-sm ring-1 ring-signal/20" role="status">
        <p><b x-text="other?.store"></b> 상품 <b class="num" x-text="other?.count"></b>개가 장바구니에 있어요.
            <span class="text-ink/70">묶음결제는 같은 매장 상품끼리만 할 수 있어요.</span></p>
        <div class="mt-2 flex gap-2">
            <a :href="other?.url" class="btn-ink !px-3 !py-1.5 text-xs">그 매장에서 마저 주문</a>
            <button type="button" @click="clearOther()" class="btn !px-3 !py-1.5 text-xs ring-1 ring-ink/10">비우고 여기서 담기</button>
        </div>
    </div>

    {{-- 카테고리 바로가기 --}}
    {{-- 상단 바(h-14) 바로 아래에 붙는 고정 줄: 배경 띠는 화면 전체 폭, 칩은 본문 열에 맞춘다 --}}
    <nav x-show="groups.length > 1" class="sticky top-14 z-20 mx-[calc(50%-50vw)] mt-8 border-b border-ink/5 bg-white/55 backdrop-blur-xl" aria-label="메뉴 카테고리">
        <div class="mx-auto flex max-w-md gap-2 overflow-x-auto px-4 py-2.5 [scrollbar-width:none]">
            <template x-for="g in groups" :key="g.name">
                <a :href="'#cat-' + encodeURIComponent(g.name)" class="shrink-0 rounded-full bg-white px-3.5 py-1.5 text-sm font-semibold ring-1 ring-ink/10 transition hover:ring-ink/25" x-text="g.name"></a>
            </template>
        </div>
    </nav>

    <template x-for="g in groups" :key="g.name">
        {{-- 바로가기로 오면 제목이 고정 줄(56 + 53px) 밑에 가리지 않게 --}}
        <section class="mt-6 scroll-mt-32" :id="'cat-' + encodeURIComponent(g.name)">
            <h2 x-show="groups.length > 1" class="mb-2 px-1 text-sm font-bold text-mist" x-text="g.name"></h2>
            <ul class="divide-y divide-ink/5 overflow-hidden rounded-3xl bg-white ring-1 ring-ink/5">
                <template x-for="p in g.items" :key="p.id">
                <li class="px-5 py-4" :class="p.soldOut && 'opacity-50'">
                    <div class="flex items-center justify-between gap-3">
                        <img x-show="p.img" :src="p.img" :alt="p.name" class="size-16 shrink-0 rounded-2xl object-cover ring-1 ring-ink/5" loading="lazy">
                        <div class="min-w-0 flex-1">
                            <p class="font-bold"><span class="product-name" :data-ko="p.name" x-text="p.name"></span>
                                <span x-show="p.alcohol" class="chip ml-1 bg-signal/10 align-middle text-[10px] text-signal">19세 이상</span></p>
                            <p x-show="p.desc" class="mt-0.5 text-xs text-mist" x-text="p.desc"></p>
                            <p x-show="p.origin || p.allergens" class="mt-0.5 text-[11px] text-mist"
                               x-text="[p.origin ? '원산지 ' + p.origin : '', p.allergens ? '알레르기 ' + p.allergens : ''].filter(Boolean).join(' · ')"></p>
                            <p x-show="!p.soldOut" class="num mt-0.5 text-sm" x-text="won(p.price) + '원'"></p>
                            <p x-show="p.soldOut" class="mt-0.5 text-sm font-semibold text-signal">품절</p>
                        </div>
                        <button type="button" x-show="!p.options.length" @click="add(p)" :disabled="p.soldOut"
                                class="btn-ghost !px-4 !py-2 text-sm" :aria-label="p.name + ' 담기'">담기</button>
                    </div>
                    <div x-show="p.options.length" class="mt-3 flex flex-wrap gap-2">
                        <template x-for="o in p.options" :key="o.id">
                            <button type="button" @click="add(p, o.id)" :disabled="o.soldOut"
                                    class="rounded-full bg-paper px-3 py-1.5 text-sm font-semibold ring-1 ring-ink/5 transition hover:ring-stick/40 disabled:line-through disabled:opacity-40">
                                <span x-text="o.name"></span><span class="num ml-1 text-xs text-mist" x-show="o.extra" x-text="'+' + won(o.extra)"></span>
                            </button>
                        </template>
                    </div>
                </li>
                </template>
            </ul>
        </section>
    </template>

    {{-- 장바구니가 메뉴 마지막 줄을 가리지 않게 여백 --}}
    <div x-show="count" class="h-56" aria-hidden="true"></div>

    {{-- 장바구니 --}}
    <div x-show="count" x-cloak x-transition.opacity class="fixed inset-x-0 bottom-[78px] z-30 mx-auto max-w-md px-4">
        <div class="rounded-[26px] bg-white p-4 shadow-2xl shadow-ink/20 ring-1 ring-ink/10">
            <ul class="max-h-40 space-y-2 overflow-auto text-sm">
                <template x-for="l in cart" :key="l.key">
                    <li class="flex items-center justify-between gap-2">
                        <span class="product-name min-w-0 truncate" :data-ko="l.name" x-text="l.name"></span>
                        <span class="flex shrink-0 items-center gap-2">
                            <button type="button" @click="dec(l)" class="size-7 rounded-full bg-paper font-bold" :aria-label="l.name + ' 하나 빼기'">−</button>
                            <span class="num w-4 text-center font-bold" x-text="l.qty"></span>
                            <button type="button" @click="l.qty++" class="size-7 rounded-full bg-paper font-bold" :aria-label="l.name + ' 하나 더'">+</button>
                        </span>
                    </li>
                </template>
            </ul>
            <div class="mt-3 flex items-center gap-2 border-t border-ink/5 pt-3">
                <div class="flex rounded-full bg-paper p-1 text-xs font-semibold" role="radiogroup" aria-label="매장 또는 포장">
                    <template x-for="d in ['포장', '매장']">
                        <button type="button" role="radio" :aria-checked="dine === d" @click="dine = d"
                                class="rounded-full px-3 py-1.5" :class="dine === d ? 'bg-ink text-paper' : 'text-mist'" x-text="d"></button>
                    </template>
                </div>
                <button type="button" @click="order()" :disabled="busy || (slots.length && !slotId) || !ready" class="btn-ink ml-auto !py-3 text-sm">
                    <span class="num" x-text="won(pay) + '원'"></span>
                    <span x-text="busy ? '주문 중…' : '주문하기'"></span>
                </button>
            </div>
            @if ($customer)
                <div class="mt-3 grid grid-cols-2 gap-2 border-t border-ink/5 pt-3 text-xs">
                    <label class="min-w-0">
                        <span class="sr-only">쿠폰</span>
                        <select x-model="couponId" class="field !py-2 text-xs">
                            <option value="">쿠폰 안 씀</option>
                            <template x-for="c in coupons" :key="c.id"><option :value="c.id" x-text="c.label"></option></template>
                        </select>
                    </label>
                    <label class="flex items-center gap-1">
                        <span class="sr-only">마일리지 사용</span>
                        <input type="number" min="0" step="100" x-model="mileage" class="field num !py-2 text-xs" :placeholder="'마일리지 (최대 ' + won(mileageCap) + ')'">
                    </label>
                    @if (($pointBalance ?? 0) > 0)
                        <label class="col-span-2 flex items-center gap-2">
                            <span class="shrink-0 text-mist">포인트 <b class="num text-ink">{{ number_format($pointBalance) }}</b></span>
                            <input type="number" min="0" step="100" x-model="point" class="field num !py-2 text-xs" placeholder="쓸 포인트">
                            <button type="button" class="shrink-0 font-semibold text-stick" @click="point = Math.min(pointBalance, total - discount - mileageUse)">모두 쓰기</button>
                        </label>
                    @endif
                    <p x-show="pointUse" class="col-span-2 text-mist">− 포인트 <span class="num" x-text="won(pointUse)"></span> → 결제할 금액 <b class="num text-ink" x-text="won(pay)"></b>원</p>
                    <p x-show="discount || mileageUse" class="col-span-2 text-mist">
                        <span class="num" x-text="won(total)"></span>원
                        <span x-show="discount">− 쿠폰 <span class="num" x-text="won(discount)"></span></span>
                        <span x-show="mileageUse">− 마일리지 <span class="num" x-text="won(mileageUse)"></span></span>
                    </p>
                    <p x-show="couponId && !discount" class="col-span-2 text-signal">이 장바구니에는 이 쿠폰을 쓸 수 없어요 (최소 금액·대상 상품 확인)</p>
                    <p x-show="Number(mileage) > 0 && !mileageUse" class="col-span-2 text-signal">마일리지는 {{ number_format($mileageMin) }}원부터 쓸 수 있어요</p>
                </div>
            @endif
            <div class="mt-3 space-y-1.5 border-t border-ink/5 pt-3 text-xs">
                <label x-show="hasAlcohol" class="flex items-start gap-2 font-semibold text-signal">
                    <input type="checkbox" x-model="adult" class="mt-0.5">
                    <span>만 19세 이상이에요. 받을 때 신분증을 보여 줄게요. (주류 필수)</span>
                </label>
                <label class="flex items-start gap-2">
                    <input type="checkbox" x-model="agree" class="mt-0.5">
                    <span>주문 내용과 <a href="{{ route('policy', 'terms') }}" target="_blank" class="row-link">이용약관</a>, 판매자에게 주문 정보 제공에 동의해요 (필수)</span>
                </label>
            </div>
            <p x-show="error" x-text="error" role="alert" class="mt-2 text-sm font-semibold text-signal"></p>
        </div>
    </div>

    {{-- A2 판매자 신원정보 고지 (전자상거래법 §20) --}}
    @if ($store->vendor)
        <section class="mt-8 rounded-3xl bg-white/60 p-4 text-[11px] leading-relaxed text-mist ring-1 ring-ink/5" aria-label="판매자 정보">
            <p class="mb-1 font-bold text-ink/70">판매자 정보</p>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                @foreach ($store->vendor->disclosure() as $k => $v)
                    <dt>{{ $k }}</dt><dd class="text-ink/70">{{ $v }}</dd>
                @endforeach
            </dl>
            <p class="mt-2">이 매장의 상품은 위 판매자가 판매하며, {{ $site['brand_name'] }}은(는) 통신판매중개자로서 거래 당사자가 아닙니다.</p>
        </section>
    @endif
</div>
@endsection

{{-- 사이트 로고 (SIREN Ticket 글자 로고). 그림 파일 없이 글자로 그린다 — 다크·라이트 모두 글자색(text-ink)을 따른다.
     $h = 로고가 차지할 높이(px). 글자 크기는 여기에 맞춰 정한다 --}}
@php($h = $h ?? 40)
@php($fs = max(15, (int) round($h * 0.42)))
<span class="font-display text-ink" style="display: inline-flex; align-items: center; gap: .4em; height: {{ $h }}px; font-size: {{ $fs }}px; font-weight: 900; line-height: 1; letter-spacing: -.02em; white-space: nowrap">
    <span>SIREN</span>
    <span class="theme-keep rounded-md bg-ink font-bold text-pick ring-1 ring-white/10" style="padding: .28em .5em; font-size: .55em; letter-spacing: .08em">TICKET</span>
</span>

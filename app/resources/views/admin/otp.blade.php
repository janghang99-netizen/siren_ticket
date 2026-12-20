@extends('layouts.backoffice')
@section('title', '관리자 OTP (2단계 인증)')
@section('eyebrow', '설정')

@section('content')
{{-- 슈퍼관리자 OTP 등록·해제 (원본 다담다 admin/admin_otp_setup.php, 2026-12-16) --}}
@if (session('status'))
    <p role="status" class="mb-4 rounded-2xl bg-stick/10 px-4 py-3 text-sm font-semibold text-stick">{{ session('status') }}</p>
@endif
<section class="max-w-2xl rounded-3xl bg-white p-6 ring-1 {{ $enabled ? 'ring-stick/40' : 'ring-ink/5' }}">
    <h2 class="font-bold">관리자 OTP <span @class(['chip ml-1', 'bg-stick text-white' => $enabled, 'bg-paper text-mist' => ! $enabled])>{{ $enabled ? '사용 중' : '꺼짐' }}</span></h2>
    <p class="mt-1 text-sm text-mist">켜 두면 운영사 계정(<b class="text-ink">{{ $user->email }}</b>)으로 로그인할 때 비밀번호 다음에 휴대폰 OTP 앱의 6자리 번호를 물어요.
        5번 틀리면 10분 동안 잠기고, 한 번 쓴 번호는 다시 못 써요. 입점업체·검표원 계정은 그대로예요.</p>

    {{-- 현재 상태 (원본 d417ab11) --}}
    @php($lockLeft = \App\Services\Auth\AdminOtp::lockedSeconds($user))
    @php($lastAuth = \App\Services\Auth\AdminOtp::lastAuth($user))
    @php($myAuth = session(\App\Services\Auth\AdminOtp::AT))
    <dl class="mt-4 grid grid-cols-[9rem_1fr] gap-x-4 gap-y-2 border-t border-ink/5 pt-4 text-sm">
        <dt class="text-mist">상태</dt>
        <dd>@if ($enabled) 사용 중 — 로그인할 때 비밀번호 다음에 OTP 번호가 필요해요.
            @elseif ($secret) <b class="text-signal">등록 진행 중</b> — 아래에서 등록을 마쳐야 켜져요.
            @else 미사용 — 비밀번호만으로 로그인돼요. @endif</dd>
        @if ($enabled)
            <dt class="text-mist">등록일</dt><dd class="num">{{ $user->otp_confirmed_at->format('Y-m-d H:i') }}</dd>
            <dt class="text-mist">마지막 OTP 인증</dt><dd class="num">{{ $lastAuth?->format('Y-m-d H:i') ?? '-' }}</dd>
            <dt class="text-mist">이 브라우저 인증</dt>
            <dd><span class="num">{{ $myAuth ? date('Y-m-d H:i', $myAuth) : '-' }}</span>
                <span class="text-xs text-mist">로그아웃하거나 {{ config('session.lifetime') }}분 동안 쓰지 않으면 끝나요. '로그인 유지'로 다시 들어와도 OTP 를 다시 물어요.</span></dd>
        @endif
        <dt class="text-mist">연속 실패</dt>
        <dd class="flex flex-wrap items-center gap-2"><span class="num">{{ $user->otp_fail_count }}회</span>
            @if ($lockLeft > 0)<span class="chip bg-signal/10 text-signal">잠김 — {{ (int) ceil($lockLeft / 60) }}분 남음</span>@endif
            @if ($user->otp_fail_count > 0 || $lockLeft > 0)
                <form method="POST" action="{{ route('admin.otp.reset-fail') }}">@csrf<button class="text-sm font-semibold text-stick">실패 횟수 초기화</button></form>
            @endif
        </dd>
    </dl>

    @if ($enabled)
        <form method="POST" action="{{ route('admin.otp.disable') }}" class="mt-4 flex flex-wrap items-center gap-2"
              onsubmit="return confirm('OTP 를 해제할까요? 다시 비밀번호만으로 로그인돼요.')">
            @csrf
            <label for="disable-code" class="sr-only">지금 OTP 번호</label>
            <input id="disable-code" name="code" inputmode="numeric" maxlength="6" class="field num w-40 tracking-[0.3em]" placeholder="지금 번호" required>
            <button class="btn-ghost !py-2.5 text-sm">해제</button>
        </form>
        @error('disable')<p role="alert" class="mt-2 text-sm font-semibold text-signal">{{ $message }}</p>@enderror
    @elseif ($secret)
        <ol class="mt-4 list-decimal space-y-1 pl-5 text-sm">
            <li>휴대폰 OTP 앱(Google Authenticator, Microsoft Authenticator 등)에서 <b>QR 코드 스캔</b>을 고르고 아래 QR 을 찍으세요.</li>
            <li>찍을 수 없으면 "키 직접 입력"에 아래 키를 넣으세요.</li>
            <li>앱에 나온 6자리 번호를 넣고 [등록 완료]를 누르세요. 지금 접속은 그대로 유지돼요.</li>
        </ol>
        <div class="mt-4 flex flex-wrap items-center gap-5">
            <div class="size-44 rounded-2xl bg-white p-2 ring-1 ring-ink/10" role="img" aria-label="OTP 등록 QR 코드"
                 x-data x-init="$el.innerHTML = await qrSvg(@js($uri))"></div>
            <p class="num break-all rounded-2xl bg-paper px-4 py-3 text-center text-lg font-bold tracking-wider">{{ trim(chunk_split($secret, 4, ' ')) }}</p>
        </div>
        <form method="POST" action="{{ route('admin.otp.confirm') }}" class="mt-4 flex flex-wrap items-center gap-2">
            @csrf
            <label for="confirm-code" class="sr-only">앱의 6자리 번호</label>
            <input id="confirm-code" name="code" inputmode="numeric" maxlength="6" class="field num w-40 tracking-[0.3em]" placeholder="앱의 6자리" required autofocus>
            <button class="btn-ink !py-2.5 text-sm">등록 완료</button>
        </form>
        <form method="POST" action="{{ route('admin.otp.cancel') }}" class="mt-2">@csrf<button class="text-sm font-semibold text-mist">등록 그만두기</button></form>
        @error('code')<p role="alert" class="mt-2 text-sm font-semibold text-signal">{{ $message }}</p>@enderror
    @else
        <form method="POST" action="{{ route('admin.otp.start') }}" class="mt-4">@csrf<button class="btn-ink !py-2.5 text-sm">등록 시작</button></form>
        @error('code')<p role="alert" class="mt-2 text-sm font-semibold text-signal">{{ $message }}</p>@enderror
    @endif

    <p class="mt-6 border-t border-ink/5 pt-4 text-xs text-mist">현재 서버 시각 <span class="num">{{ now()->format('Y-m-d H:i:s') }}</span> — 휴대폰 시각과 30초 넘게 차이 나면 번호가 맞지 않아요.
        휴대폰을 잃어버렸으면 서버에서 <code>php artisan admin:otp-off {{ $user->email }}</code> 로 끌 수 있어요.</p>
</section>
@endsection

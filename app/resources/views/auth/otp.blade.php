<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OTP 확인 · {{ $site['brand_name'] }}</title>
    <link href="https://fonts.googleapis.com/css2?family=Unbounded:wght@700;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/variable/pretendardvariable-dynamic-subset.min.css">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="grid min-h-dvh place-items-center px-4">
    {{-- 슈퍼관리자 OTP (원본 다담다 admin/index.php 2단계) — 비밀번호는 맞았고, OTP 앱 번호를 넣으면 관리 화면이 열린다 --}}
    <div class="w-full max-w-sm rounded-[28px] bg-white/75 p-7 shadow-[0_30px_80px_-40px_rgba(23,19,43,.4)] ring-1 ring-white backdrop-blur-xl">
        <p class="font-display text-xl font-black">{{ $site['brand_name'] }}</p>
        <h1 class="mt-1 text-lg font-bold">OTP 번호 입력</h1>
        <p class="mt-1 text-sm text-mist"><b class="text-ink">{{ $user->email }}</b> 비밀번호가 확인됐어요. OTP 앱에 보이는 6자리 번호를 5분 안에 넣어 주세요.</p>

        <form method="POST" action="{{ route('login.otp.verify') }}" class="mt-6">
            @csrf
            <label for="code" class="label">OTP 번호</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9 ]*"
                   class="field num text-center text-lg tracking-[0.4em]" placeholder="000000" required autofocus @disabled($lockedMin > 0)>
            @if ($lockedMin > 0)
                <p role="alert" class="mt-2 text-sm font-semibold text-signal">여러 번 틀려 잠겼어요. {{ $lockedMin }}분 뒤에 다시 해 주세요.</p>
            @endif
            @error('code')<p role="alert" class="mt-2 text-sm font-semibold text-signal">{{ $message }}</p>@enderror
            <button class="btn-ink mt-6 w-full" @disabled($lockedMin > 0)>확인</button>
        </form>
        <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">
            @csrf
            <button class="text-sm font-semibold text-stick">처음으로 (로그아웃)</button>
        </form>
    </div>
</body>
</html>

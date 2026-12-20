<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminOtp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 슈퍼관리자 OTP — 비밀번호(또는 로그인 유지 쿠키)로 로그인됐어도 이 세션에서 OTP 를 통과하지 않았으면
 * OTP 입력 화면 말고는 아무 화면도 열어 주지 않는다. 원본 admin_secure()·happy_member_secure() 의 OTP 확인과 같은 자리.
 */
class EnsureAdminOtp
{
    private const OPEN = ['login.otp', 'login.otp.verify', 'logout', 'login'];

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        if (! $request->hasSession() || ! $guard->check() || ! AdminOtp::required($request, $guard->user())) {
            return $next($request);
        }
        if (in_array($request->route()?->getName(), self::OPEN, true)) {
            return $next($request);
        }
        if (! $request->expectsJson() && $request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return $request->expectsJson()
            ? response()->json(['message' => 'OTP 인증이 필요해요.'], 401)
            : redirect()->route('login.otp');
    }
}

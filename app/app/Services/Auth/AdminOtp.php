<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * 슈퍼관리자 OTP(2단계 인증) — 원본 다담다 inc/lib_admin_otp.php(2026-12-16) 이식.
 *  · TOTP(RFC 6238, 30초/6자리) 는 회원 2단계 인증과 같은 Totp 를 쓴다. 앞뒤 30초 허용.
 *  · 5번 틀리면 10분 잠금, 한 번 쓴 번호는 다시 못 쓴다.
 *  · 비밀번호가 맞아도 OTP 를 통과하기 전에는 세션에 '통과' 표시가 없어 관리 화면이 열리지 않는다(EnsureAdminOtp).
 *    로그인 유지 쿠키로 새 세션이 열려도 마찬가지로 OTP 를 다시 묻는다.
 *  · 입점업체·검표원 계정은 대상이 아니다. OTP 를 등록하지 않으면 예전과 똑같다.
 */
class AdminOtp
{
    public const SESSION = 'admin_otp_ok';        // 통과한 계정 id

    public const SINCE = 'admin_otp_since';       // OTP 를 묻기 시작한 시각 — 5분 안에 넣어야 한다

    public const AT = 'admin_otp_at';             // 이 세션에서 OTP 를 통과한 시각 (OTP 관리 화면에 보인다)

    public const MAX_FAIL = 5;

    public const LOCK_SEC = 600;

    public const PENDING_SEC = 300;

    public const ISSUER = 'SIREN-admin';

    public static function enabled(?User $u): bool
    {
        return $u !== null && $u->isSuperAdmin() && $u->otp_confirmed_at !== null && $u->otp_secret !== null;
    }

    /** 이 세션에서 OTP 를 더 넣어야 하는가 */
    public static function required(Request $request, ?User $u): bool
    {
        return self::enabled($u) && $request->session()->get(self::SESSION) !== $u->getKey();
    }

    public static function pass(Request $request, User $u): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION, $u->getKey());
        $request->session()->put(self::AT, now()->timestamp);
        $request->session()->forget(self::SINCE);
    }

    /** 잠겨 있으면 남은 초 */
    public static function lockedSeconds(User $u): int
    {
        return $u->otp_locked_until && $u->otp_locked_until->isFuture() ? (int) ceil(now()->diffInSeconds($u->otp_locked_until)) : 0;
    }

    /**
     * 번호 확인. 맞으면 null, 틀리면 화면에 보일 문구.
     * $secret 를 주면(등록 확인) 그 키로 확인하고 실패 수는 세지 않는다.
     */
    public static function check(User $u, string $code, ?string $secret = null): ?string
    {
        if ($secret === null && ($left = self::lockedSeconds($u)) > 0) {
            return '여러 번 틀려 잠겼어요. '.max(1, (int) ceil($left / 60)).'분 뒤에 다시 해 주세요.';
        }
        $code = (string) preg_replace('/\D/', '', $code);
        $step = Totp::verify($secret ?? (string) $u->otp_secret, $code, $secret === null ? $u->otp_last_step : null, now()->timestamp);
        if ($step !== null) {
            $u->forceFill(['otp_last_step' => $step, 'otp_fail_count' => 0, 'otp_locked_until' => null])->save();

            return null;
        }
        if ($secret !== null) {
            return 'OTP 앱의 6자리 번호가 맞지 않아요. 휴대폰 시간이 맞는지도 확인해 주세요.';
        }
        $fail = $u->otp_fail_count + 1;
        if ($fail >= self::MAX_FAIL) {
            $u->forceFill(['otp_fail_count' => 0, 'otp_locked_until' => now()->addSeconds(self::LOCK_SEC)])->save();

            return self::MAX_FAIL.'번 틀려 10분 동안 잠겼어요.';
        }
        $u->forceFill(['otp_fail_count' => $fail])->save();

        return 'OTP 번호가 맞지 않아요. 남은 시도 '.(self::MAX_FAIL - $fail).'번. 한 번 쓴 번호는 다시 못 써요 — 30초 뒤 새 번호로 해 주세요.';
    }

    /** 마지막으로 OTP 를 통과한 시각 (번호의 시간칸으로 계산) */
    public static function lastAuth(User $u): ?\Illuminate\Support\Carbon
    {
        return $u->otp_last_step ? \Illuminate\Support\Carbon::createFromTimestamp($u->otp_last_step * 30, config('app.timezone')) : null;
    }

    public static function disable(User $u): void
    {
        $u->forceFill(['otp_secret' => null, 'otp_confirmed_at' => null, 'otp_last_step' => null, 'otp_fail_count' => 0, 'otp_locked_until' => null])->save();
    }
}

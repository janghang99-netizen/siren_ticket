<?php

namespace App\Http\Controllers;

use App\Services\Auth\AdminOtp;
use App\Services\Auth\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** 슈퍼관리자 OTP — 로그인 때 번호 입력(challenge), 관리자 화면에서 등록·해제 (원본 admin/index.php · admin_otp_setup.php) */
class AdminOtpController extends Controller
{
    /** 비밀번호를 통과한 뒤 OTP 입력 화면 */
    public function challenge(Request $request): View|RedirectResponse
    {
        $user = Auth::guard('web')->user();
        if (! $user || ! AdminOtp::required($request, $user)) {
            return redirect()->to(AuthController::home($user));
        }
        if ($this->expired($request)) {
            return $this->restart($request);
        }

        return view('auth.otp', ['user' => $user, 'lockedMin' => (int) ceil(AdminOtp::lockedSeconds($user) / 60)]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = Auth::guard('web')->user();
        if (! $user || ! AdminOtp::required($request, $user)) {
            return redirect()->to(AuthController::home($user));
        }
        if ($this->expired($request)) {
            return $this->restart($request);
        }
        $code = $request->validate(['code' => ['required', 'string', 'max:12']])['code'];
        if ($err = AdminOtp::check($user, $code)) {
            return back()->withErrors(['code' => $err]);
        }
        AdminOtp::pass($request, $user);

        return redirect()->intended(AuthController::home($user));
    }

    /** OTP 입력은 5분 안에 — 넘으면 비밀번호부터 다시 */
    private function expired(Request $request): bool
    {
        $since = $request->session()->get(AdminOtp::SINCE);
        if (! $since) {
            $request->session()->put(AdminOtp::SINCE, now()->timestamp);

            return false;
        }

        return now()->timestamp - (int) $since > AdminOtp::PENDING_SEC;
    }

    private function restart(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'OTP 입력 시간(5분)이 지났어요. 다시 로그인해 주세요.');
    }

    // ───────────────────────── 등록·해제 (슈퍼관리자) ─────────────────────────

    public function show(Request $request): View
    {
        $user = $request->user();
        $secret = $request->session()->get('admin_otp_setup');

        return view('admin.otp', [
            'user' => $user,
            'enabled' => AdminOtp::enabled($user),
            'secret' => AdminOtp::enabled($user) ? null : $secret,
            'uri' => $secret ? Totp::uri($secret, $user->email, AdminOtp::ISSUER) : null,
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        if (AdminOtp::enabled($request->user())) {
            return back()->withErrors(['code' => 'OTP 가 이미 켜져 있어요. 바꾸려면 먼저 해제해 주세요.']);
        }
        $request->session()->put('admin_otp_setup', Totp::newSecret());

        return redirect()->route('admin.otp');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $secret = $request->session()->get('admin_otp_setup');
        $code = $request->validate(['code' => ['required', 'string', 'max:12']])['code'];
        if (! $secret || AdminOtp::enabled($user)) {
            return redirect()->route('admin.otp');
        }
        if ($err = AdminOtp::check($user, $code, $secret)) {
            return back()->withErrors(['code' => $err]);
        }
        $user->forceFill(['otp_secret' => $secret, 'otp_confirmed_at' => now()])->save();
        $request->session()->forget('admin_otp_setup');
        AdminOtp::pass($request, $user);   // 지금 접속은 그대로 유지

        return redirect()->route('admin.otp')->with('status', 'OTP 를 켰어요. 다음 로그인부터 비밀번호 다음에 OTP 번호를 물어요.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget('admin_otp_setup');

        return redirect()->route('admin.otp');
    }

    /** 연속 실패 수·잠금 풀기 (원본 d417ab11 '실패 횟수 초기화') */
    public function resetFail(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['otp_fail_count' => 0, 'otp_locked_until' => null])->save();

        return redirect()->route('admin.otp')->with('status', '실패 횟수를 초기화했어요.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $user = $request->user();
        $code = $request->validate(['code' => ['required', 'string', 'max:12']])['code'];
        if (! AdminOtp::enabled($user)) {
            return redirect()->route('admin.otp');
        }
        if ($err = AdminOtp::check($user, $code)) {
            return back()->withErrors(['disable' => $err]);
        }
        AdminOtp::disable($user);

        return redirect()->route('admin.otp')->with('status', 'OTP 를 해제했어요. 다시 비밀번호만으로 로그인돼요.');
    }
}

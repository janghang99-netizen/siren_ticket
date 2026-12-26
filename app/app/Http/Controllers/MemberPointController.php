<?php

namespace App\Http\Controllers;

use App\Models\PointAccount;
use App\Models\PointRefund;
use App\Services\OrderException;
use App\Services\Points\PointRefundService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/** 회원의 유상 포인트: 잔액 · 충전 건별 유효기간 · 사용 내역 · 환급 신청 */
class MemberPointController extends Controller
{
    public function index(Request $request): View
    {
        $account = PointAccount::where('member_id', $request->user('member')->id)->first();

        return view('member.points', [
            'enabled' => (bool) config('siren.points.enabled'),
            'account' => $account,
            'lots' => $account ? $account->lots()->where('status', 'active')->where('remaining', '>', 0)->orderByRaw('expires_at is null, expires_at')->get() : collect(),
            'entries' => $account ? $account->entries()->orderByDesc('seq')->paginate(30) : null,
            'refunds' => $account ? PointRefund::where('account_id', $account->id)->orderByDesc('id')->limit(5)->get() : collect(),
        ]);
    }

    /** 환급 신청 화면: 전액을 돌려받으면 얼마인지 미리 보여 준다 (포인트 기능이 꺼져 있어도 남은 포인트는 환급받을 수 있다) */
    public function refundForm(Request $request, PointRefundService $refunds): View
    {
        $member = $request->user('member');
        $account = PointAccount::where('member_id', $member->id)->first();
        $balance = (int) ($account?->balance ?? 0);
        $quote = null;
        if ($balance > 0 && $account->isActive()) {
            try {
                $quote = $refunds->quote($member, $balance);
            } catch (OrderException) {
                $quote = null;   // 전부 만료 직전 등 — 화면에서 안내만 한다
            }
        }

        return view('member.point-refund', [
            'member' => $member, 'account' => $account, 'balance' => $balance, 'quote' => $quote,
            'pending' => $account ? PointRefund::where('account_id', $account->id)->where('status', 'requested')->first() : null,
            'rules' => config('siren.points.refund'),
        ]);
    }

    public function refundStore(Request $request, PointRefundService $refunds): RedirectResponse
    {
        $member = $request->user('member');
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'bank_name' => ['required', 'string', 'max:40'],
            'bank_account' => ['required', 'string', 'regex:/^[0-9-]{6,30}$/'],
            'bank_holder' => ['required', 'string', 'max:40'],
            'password' => [$member->password ? 'required' : 'nullable', 'string'],
            'agree' => ['accepted'],
        ], [
            'bank_account.regex' => '계좌번호는 숫자와 - 만 넣어 주세요.',
            'agree.accepted' => '환급 금액과 수수료를 확인하고 동의해 주세요.',
        ]);
        // 로그인된 화면을 다른 사람이 쓰는 경우를 막는다: 돈이 나가는 신청이라 비밀번호를 다시 확인
        if ($member->password && ! Hash::check($data['password'], $member->password)) {
            return back()->withInput($request->except('password', 'bank_account'))->withErrors(['password' => '비밀번호가 맞지 않아요.']);
        }
        try {
            $refunds->request($member, (int) $data['amount'], $data['bank_name'], $data['bank_account'], $data['bank_holder']);
        } catch (OrderException $e) {
            return back()->withInput($request->except('password', 'bank_account'))->withErrors(['amount' => $e->getMessage()]);
        }

        return redirect()->route('member.points')->with('status', '환급을 신청했어요. 확인 뒤 입금해 드려요.');
    }

    public function refundWithdraw(Request $request, PointRefund $refund, PointRefundService $refunds): RedirectResponse
    {
        abort_unless($refund->member_id === $request->user('member')->id, 404);
        try {
            $refunds->withdraw($refund);
        } catch (OrderException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }

        return redirect()->route('member.points')->with('status', '환급 신청을 취소했어요. 포인트를 돌려드렸어요.');
    }
}

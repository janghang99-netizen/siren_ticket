<?php

namespace App\Http\Controllers;

use App\Models\PointAccount;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 회원의 유상 포인트: 잔액 · 충전 건별 유효기간 · 사용 내역 (조회만) */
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
        ]);
    }
}

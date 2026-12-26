<?php

namespace App\Http\Controllers;

use App\Models\PointRefund;
use App\Services\OrderException;
use App\Services\Points\PointRefundService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 운영사: 유상 포인트 환급 신청 처리 (계좌로 입금한 뒤 완료, 또는 반려해 포인트를 되돌림) */
class PointRefundAdminController extends Controller
{
    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['requested', 'paid', 'rejected', 'withdrawn'], true) ? $request->query('status') : 'requested';

        return view('admin.point-refunds', [
            'status' => $status,
            'refunds' => PointRefund::with('member:id,name,phone')->where('status', $status)->orderByDesc('id')->paginate(30)->withQueryString(),
            'waiting' => ['count' => PointRefund::where('status', 'requested')->count(), 'payout' => (int) PointRefund::where('status', 'requested')->sum('payout')],
        ]);
    }

    public function pay(Request $request, PointRefund $refund, PointRefundService $refunds): RedirectResponse
    {
        return $this->act(fn () => $refunds->markPaid($refund, $request->user()->id, $request->input('memo')), '입금 완료로 처리했어요.');
    }

    public function reject(Request $request, PointRefund $refund, PointRefundService $refunds): RedirectResponse
    {
        $request->validate(['memo' => ['required', 'string', 'max:200']], ['memo.required' => '반려 사유를 적어 주세요.']);

        return $this->act(fn () => $refunds->reject($refund, $request->user()->id, $request->input('memo')), '반려하고 포인트를 되돌렸어요.');
    }

    private function act(\Closure $work, string $ok): RedirectResponse
    {
        try {
            $work();
        } catch (OrderException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }

        return back()->with('status', $ok);
    }
}

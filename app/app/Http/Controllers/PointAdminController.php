<?php

namespace App\Http\Controllers;

use App\Models\PointAccount;
use App\Models\PointDailyStat;
use App\Services\Points\PointLedger;
use App\Services\Points\PointLimitGuard;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 운영사 유상 포인트 관리 — 조회만 한다.
 * 유상 포인트에는 관리자 수동 지급·차감 화면을 두지 않는다(돈 주고 산 포인트는 결제·취소·환급 기록으로만 움직인다).
 */
class PointAdminController extends Controller
{
    public function index(Request $request, PointLimitGuard $limits, \App\Services\Points\Anchor\PointAnchorChain $chain): View
    {
        $q = trim((string) $request->query('q'));
        $accounts = PointAccount::with('member:id,name,phone')
            ->when($request->query('status'), fn ($w, $s) => $w->where('status', $s))
            ->when($q !== '', fn ($w) => $w->whereHas('member', fn ($m) => $m->where('phone', 'like', '%'.preg_replace('/\D/', '', $q).'%')->orWhere('name', 'like', "%{$q}%")))
            ->orderByDesc('balance')->paginate(30)->withQueryString();

        return view('admin.points', [
            'usage' => $limits->usage(),
            'enabled' => (bool) config('siren.points.enabled'),
            'caps' => ['balance' => (int) config('siren.points.exempt_balance_cap'), 'yearly' => (int) config('siren.points.exempt_yearly_cap'), 'block' => (int) config('siren.points.block_percent')],
            'stats' => PointDailyStat::orderByDesc('date')->limit(14)->get(),
            'accounts' => $accounts,
            'frozen' => PointAccount::where('status', 'frozen')->count(),
            'batches' => \App\Models\PointAnchorBatch::orderByDesc('id')->limit(10)->get(),
            'anchor' => [
                'on' => $chain->enabled(), 'network' => $chain->network(), 'contract' => $chain->contract(),
                'unsealed' => \App\Models\PointEntry::whereNull('batch_id')->count(),
                'explorer' => rtrim((string) config('siren.nft.kaia.explorer'), '/'),
            ],
        ]);
    }

    public function show(PointAccount $account, PointLedger $ledger): View
    {
        return view('admin.point-account', [
            'account' => $account->load('member:id,name,phone'),
            'issues' => $ledger->verify($account),
            'lots' => $account->lots()->orderByDesc('id')->get(),
            'entries' => $account->entries()->orderByDesc('seq')->paginate(50),
        ]);
    }
}

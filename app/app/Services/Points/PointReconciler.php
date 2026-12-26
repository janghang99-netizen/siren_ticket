<?php

namespace App\Services\Points;

use App\Models\PointAccount;
use App\Models\PointDailyStat;
use App\Models\PointEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * 일일 대사: 모든 계정을 처음부터 다시 계산하고(잔액 = 묶음 잔량 합 = 원장 합, 해시 체인), 하루 집계를 남긴다.
 * 어긋난 계정은 동결하고 알린다 — 자동으로 고치지 않는다(원인을 모르고 맞추면 사고를 덮는다).
 */
class PointReconciler
{
    public function __construct(private PointLedger $ledger, private PointLimitGuard $limits) {}

    public function run(?CarbonInterface $day = null): PointDailyStat
    {
        $day = ($day ?? now())->copy()->startOfDay();
        $issues = [];
        PointAccount::orderBy('id')->chunkById(200, function ($accounts) use (&$issues) {
            foreach ($accounts as $account) {
                $found = $this->ledger->verify($account);
                if ($found === []) {
                    continue;
                }
                $issues[] = ['account_id' => $account->id, 'member_id' => $account->member_id, 'issues' => $found];
                if ($account->isActive()) {
                    $account->update(['status' => 'frozen', 'frozen_reason' => mb_substr('일일 대사 불일치: '.$found[0], 0, 200)]);
                }
                Log::critical('[포인트 대사] 계정이 원장과 맞지 않아 동결했습니다', ['account_id' => $account->id, 'issues' => $found]);
            }
        });

        $sum = fn (string $type) => (int) abs((int) PointEntry::where('type', $type)
            ->whereBetween('created_at', [$day, $day->copy()->endOfDay()])->sum('amount'));
        $usage = $this->limits->usage($day->copy()->endOfDay());

        $totals = [
            'charged' => $sum('charge'), 'spent' => $sum('spend'), 'restored' => $sum('restore'),
            'refunded' => max(0, $sum('refund') - $sum('refund_revert')), 'expired' => $sum('expire'),
            'outstanding' => $usage['outstanding'], 'issued_year' => $usage['issued_year'], 'issued_12m' => $usage['issued_12m'],
            'accounts' => PointAccount::count(), 'mismatches' => count($issues), 'issues' => $issues ?: null,
        ];
        // 날짜 열은 DB 마다 저장 모양이 달라(시각이 붙기도 한다) 날짜로만 비교해 같은 날 줄을 찾는다
        $stat = PointDailyStat::whereDate('date', $day->toDateString())->first();
        $stat ? $stat->update($totals) : $stat = PointDailyStat::create(['date' => $day->toDateString()] + $totals);

        return $stat;
    }
}

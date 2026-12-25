<?php

namespace App\Services\Points;

use App\Models\PointAccount;
use App\Models\PointEntry;
use App\Services\OrderException;
use Carbon\CarbonInterface;

/**
 * 선불전자지급수단 등록 면제 한도 감시 (전자금융거래법 시행령 제15조 제5항: 발행잔액 30억 원, 연간 총발행액 500억 원 — 둘 다 미만이어야 면제).
 *
 * 산정방법은 금융위 고시에 있고 아직 확인하지 못했다 → 보수적으로 잡는다:
 *  - 발행잔액 = 지금 미사용 잔액 전부
 *  - 연간 총발행액 = 올해 누계와 최근 12개월 중 큰 쪽. 취소·환급분을 빼지 않는다.
 * 한도에 가까워지면 신규 충전을 스스로 막는다(넘긴 뒤 미등록 발행은 형사처벌 대상).
 */
class PointLimitGuard
{
    /** @return array{outstanding:int, issued_year:int, issued_12m:int, balance_pct:float, issued_pct:float, pct:float, level:string, charging_allowed:bool} */
    public function usage(?CarbonInterface $at = null): array
    {
        $at ??= now();
        $outstanding = (int) PointAccount::sum('balance');
        $issuedYear = $this->issued($at->copy()->startOfYear(), $at);
        $issued12m = $this->issued($at->copy()->subYear(), $at);
        $balancePct = $outstanding / max(1, (int) config('siren.points.exempt_balance_cap')) * 100;
        $issuedPct = max($issuedYear, $issued12m) / max(1, (int) config('siren.points.exempt_yearly_cap')) * 100;
        $pct = max($balancePct, $issuedPct);
        $block = (float) config('siren.points.block_percent', 90);
        $level = 'ok';
        foreach ((array) config('siren.points.warn_percents', [60, 80]) as $w) {
            if ($pct >= $w) {
                $level = 'warn'.$w;
            }
        }
        if ($pct >= $block) {
            $level = 'blocked';
        }

        return ['outstanding' => $outstanding, 'issued_year' => $issuedYear, 'issued_12m' => $issued12m,
            'balance_pct' => round($balancePct, 2), 'issued_pct' => round($issuedPct, 2), 'pct' => round($pct, 2),
            'level' => $level, 'charging_allowed' => $level !== 'blocked'];
    }

    /** 이 금액을 새로 충전받아도 되는가 (충전 건을 만들기 전에 부른다). 안 되면 예외 */
    public function assertCanCharge(?PointAccount $account, int $amount): void
    {
        if (! config('siren.points.enabled')) {
            throw new OrderException('포인트 충전은 아직 준비 중이에요.', 'point_disabled', 403);
        }
        if ($account && ! $account->isActive()) {
            throw new OrderException('포인트 계정을 확인하고 있어 지금은 충전할 수 없어요.', 'point_frozen', 409);
        }
        $hold = (int) config('siren.points.hold_cap');
        if (($account?->balance ?? 0) + $amount > $hold) {
            throw new OrderException('보유할 수 있는 포인트는 '.number_format($hold).'원까지예요.', 'point_hold_cap', 409);
        }
        $u = $this->usage();
        $block = (float) config('siren.points.block_percent', 90) / 100;
        if ($u['outstanding'] + $amount >= (int) config('siren.points.exempt_balance_cap') * $block
            || max($u['issued_year'], $u['issued_12m']) + $amount >= (int) config('siren.points.exempt_yearly_cap') * $block) {
            throw new OrderException('지금은 포인트 충전을 받을 수 없어요. 잠시 뒤 다시 시도해 주세요.', 'point_limit', 503);
        }
    }

    private function issued(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) PointEntry::where('type', 'charge')->whereBetween('created_at', [$from, $to])->sum('amount');
    }
}

<?php

namespace App\Services\Points;

use App\Models\Member;
use App\Models\PointAccount;
use App\Models\PointEntry;
use App\Models\PointEntryLot;
use App\Models\PointLot;
use App\Services\OrderException;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 유상 포인트의 유일한 기록 통로. 잔액·묶음(lot)·원장을 항상 한 트랜잭션에서 함께 바꾼다.
 *
 *  - 진실의 원천은 이 DB 원장이다. 블록체인에는 나중에 원장의 해시만 올린다(체인이 멈춰도 충전·사용은 계속된다).
 *  - 모든 변경은 계정 행을 잠근 뒤에 한다(잠금 순서: 계정 → 묶음 id 순). 같은 잔액을 동시에 두 번 쓰지 못한다.
 *  - 모든 기록에 idem_key 가 있다. 같은 충전·같은 주문의 차감·같은 취소의 복구가 다시 들어오면 처음 기록을 돌려준다.
 *  - 금액은 원 단위 양의 정수. 호출자가 사용자 입력을 그대로 넘기지 않는다(충전 금액은 결제대행사 조회값, 사용 금액은 서버가 계산한 주문 금액).
 */
class PointLedger
{
    /** 한 번에 다룰 수 있는 최대 금액 (입력 실수·넘침 방지). 등록 면제 한도(30억)보다 훨씬 작게. */
    public const MAX_AMOUNT = 100_000_000;

    /** 회원의 포인트 계정 (없으면 만든다) */
    public function account(Member $member): PointAccount
    {
        try {
            return PointAccount::firstOrCreate(['member_id' => $member->id]);
        } catch (UniqueConstraintViolationException) {
            return PointAccount::where('member_id', $member->id)->firstOrFail();   // 동시 요청이 먼저 만들었다
        }
    }

    /**
     * 적립 (충전 확정). origin 은 이 적립의 출처(예: charge:PC2612250001) — 같은 출처는 한 번만 적립된다.
     */
    public function credit(Member $member, int $amount, string $origin, ?CarbonInterface $expiresAt = null,
        ?string $subject = null, string $kind = 'paid', ?int $actorId = null, ?string $reason = null): PointEntry
    {
        $this->assertAmount($amount);
        $idem = 'credit:'.$origin;
        if ($done = $this->replay($idem, $amount)) {
            return $done;
        }
        $account = $this->account($member);

        return $this->guarded($idem, $amount, fn () => DB::transaction(function () use ($account, $amount, $origin, $expiresAt, $subject, $kind, $actorId, $reason, $idem) {
            $acc = $this->lock($account->id);
            if ($done = $this->replay($idem, $amount)) {
                return $done;
            }
            // 동결된 계정에도 적립은 한다 — 고객이 이미 돈을 냈다. 쓰는 것만 막는다.
            $lot = PointLot::create(['account_id' => $acc->id, 'origin' => $origin, 'kind' => $kind,
                'granted' => $amount, 'remaining' => $amount, 'expires_at' => $expiresAt, 'status' => 'active']);

            return $this->append($acc, 'charge', $amount, $idem, [$lot->id => $amount], $subject, null, $actorId, $reason);
        }, 3));
    }

    /**
     * 사용 (주문·티켓 결제). subject 는 주문번호·티켓번호 — 한 번만 차감된다.
     * 만료가 가까운 묶음부터 쓴다.
     */
    public function spend(Member $member, int $amount, string $subject): PointEntry
    {
        $this->assertAmount($amount);
        $idem = 'spend:'.$subject;
        if ($done = $this->replay($idem, -$amount)) {
            return $done;
        }
        $account = $this->account($member);

        return $this->guarded($idem, -$amount, fn () => DB::transaction(function () use ($account, $amount, $subject, $idem) {
            $acc = $this->lock($account->id);
            if ($done = $this->replay($idem, -$amount)) {
                return $done;
            }
            if (! $acc->isActive()) {
                throw new OrderException('포인트 계정을 확인하고 있어 지금은 쓸 수 없어요. 고객센터로 문의해 주세요.', 'point_frozen', 409);
            }
            $lots = PointLot::where('account_id', $acc->id)->where('status', 'active')->where('remaining', '>', 0)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByRaw('case when expires_at is null then 1 else 0 end')->orderBy('expires_at')->orderBy('id')
                ->lockForUpdate()->get();
            if ($lots->sum('remaining') < $amount) {
                throw new OrderException('포인트가 부족해요.', 'point_short', 409);
            }
            $left = $amount;
            $moves = [];
            foreach ($lots as $lot) {
                if ($left === 0) {
                    break;
                }
                $take = min($left, $lot->remaining);
                $lot->update(['remaining' => $lot->remaining - $take, 'status' => $lot->remaining === $take ? 'depleted' : 'active']);
                $moves[$lot->id] = -$take;
                $left -= $take;
            }

            return $this->append($acc, 'spend', -$amount, $idem, $moves, $subject);
        }, 3));
    }

    /**
     * 사용 취소 → 복구. 처음 차감했던 계정의 원래 묶음으로 돌려준다 (티켓이 양도됐어도 결제한 사람에게).
     * 부분 복구를 여러 번 할 수 있지만 합계가 사용액을 넘지 못한다. idemKey 가 같으면 한 번만.
     */
    public function restore(string $subject, int $amount, string $idemKey, ?string $reason = null): PointEntry
    {
        $this->assertAmount($amount);
        $idem = 'restore:'.$idemKey;
        if ($done = $this->replay($idem, $amount)) {
            return $done;
        }
        $spend = PointEntry::where('idem_key', 'spend:'.$subject)->first();
        if (! $spend) {
            throw new OrderException('포인트로 결제한 기록이 없어요.', 'point_no_spend', 404);
        }

        return $this->guarded($idem, $amount, fn () => DB::transaction(function () use ($spend, $amount, $idem, $subject, $reason) {
            $acc = $this->lock($spend->account_id);
            if ($done = $this->replay($idem, $amount)) {
                return $done;
            }
            $restoreIds = PointEntry::where('reversal_of', $spend->id)->pluck('id');
            $already = (int) PointEntry::whereIn('id', $restoreIds)->sum('amount');
            if ($already + $amount > -$spend->amount) {
                throw new OrderException('사용한 포인트보다 많이 되돌릴 수 없어요.', 'point_over_restore', 409);
            }
            $returned = PointEntryLot::whereIn('entry_id', $restoreIds)->selectRaw('lot_id, sum(amount) as s')->groupBy('lot_id')->pluck('s', 'lot_id');
            $left = $amount;
            $moves = [];
            // 늦게 만료되는 묶음부터 채운다 (차감의 반대 순서) — 고객에게 유리하게
            foreach (PointEntryLot::where('entry_id', $spend->id)->orderByDesc('id')->get() as $used) {
                if ($left === 0) {
                    break;
                }
                $room = -$used->amount - (int) ($returned[$used->lot_id] ?? 0);
                if ($room <= 0) {
                    continue;
                }
                $give = min($left, $room);
                $lot = PointLot::whereKey($used->lot_id)->lockForUpdate()->firstOrFail();
                $attrs = ['remaining' => $lot->remaining + $give, 'status' => 'active'];
                if ($lot->expires_at && $lot->expires_at->lte(now())) {
                    // 이미 유효기간이 지난 묶음: 돌려받자마자 사라지지 않게 유예 기간을 준다
                    $attrs['expires_at'] = now()->addDays((int) config('siren.points.restore_grace_days', 30));
                }
                $lot->update($attrs);
                $moves[$lot->id] = $give;
                $left -= $give;
            }
            if ($left !== 0) {
                throw new \LogicException("포인트 복구 대상 묶음이 모자랍니다 (사용 기록 #{$spend->id}).");
            }

            return $this->append($acc, 'restore', $amount, $idem, $moves, $subject, $spend->id, null, $reason);
        }, 3));
    }

    /**
     * 환급 (회원에게 현금으로 돌려주기 위해 포인트를 뺀다). requestNo 는 환급 신청번호 — 한 번만 빠진다.
     * 만료가 가까운 묶음부터 뺀다. 수수료 계산·지급 기록은 PointRefundService 가 한다.
     */
    public function refund(Member $member, int $amount, string $requestNo, ?string $reason = null): PointEntry
    {
        $this->assertAmount($amount);
        $idem = 'refund:'.$requestNo;
        if ($done = $this->replay($idem, -$amount)) {
            return $done;
        }
        $account = $this->account($member);

        return $this->guarded($idem, -$amount, fn () => DB::transaction(function () use ($account, $amount, $requestNo, $idem, $reason) {
            $acc = $this->lock($account->id);
            if ($done = $this->replay($idem, -$amount)) {
                return $done;
            }
            if (! $acc->isActive()) {
                throw new OrderException('포인트 계정을 확인하고 있어 지금은 환급할 수 없어요. 고객센터로 문의해 주세요.', 'point_frozen', 409);
            }
            $lots = PointLot::where('account_id', $acc->id)->where('status', 'active')->where('remaining', '>', 0)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByRaw('case when expires_at is null then 1 else 0 end')->orderBy('expires_at')->orderBy('id')
                ->lockForUpdate()->get();
            if ($lots->sum('remaining') < $amount) {
                throw new OrderException('포인트가 부족해요.', 'point_short', 409);
            }
            $left = $amount;
            $moves = [];
            foreach ($lots as $lot) {
                if ($left === 0) {
                    break;
                }
                $take = min($left, $lot->remaining);
                $lot->update(['remaining' => $lot->remaining - $take, 'status' => $lot->remaining === $take ? 'depleted' : 'active']);
                $moves[$lot->id] = -$take;
                $left -= $take;
            }

            return $this->append($acc, 'refund', -$amount, $idem, $moves, 'refund:'.$requestNo, null, null, $reason);
        }, 3));
    }

    /** 환급 신청을 거절·철회: 뺐던 포인트를 원래 묶음으로 전부 되돌린다. 한 번만. */
    public function refundRevert(string $requestNo, ?int $actorId = null, ?string $reason = null): PointEntry
    {
        $refund = PointEntry::where('idem_key', 'refund:'.$requestNo)->first();
        if (! $refund) {
            throw new OrderException('환급 기록이 없어요.', 'point_no_refund', 404);
        }
        $amount = -$refund->amount;
        $idem = 'refund_revert:'.$requestNo;
        if ($done = $this->replay($idem, $amount)) {
            return $done;
        }

        return $this->guarded($idem, $amount, fn () => DB::transaction(function () use ($refund, $amount, $idem, $actorId, $reason) {
            $acc = $this->lock($refund->account_id);
            if ($done = $this->replay($idem, $amount)) {
                return $done;
            }
            $moves = [];
            foreach (PointEntryLot::where('entry_id', $refund->id)->get() as $used) {
                $lot = PointLot::whereKey($used->lot_id)->lockForUpdate()->firstOrFail();
                $attrs = ['remaining' => $lot->remaining - $used->amount, 'status' => 'active'];
                if ($lot->expires_at && $lot->expires_at->lte(now())) {
                    $attrs['expires_at'] = now()->addDays((int) config('siren.points.restore_grace_days', 30));
                }
                $lot->update($attrs);
                $moves[$lot->id] = -$used->amount;
            }

            return $this->append($acc, 'refund_revert', $amount, $idem, $moves, $refund->subject, $refund->id, $actorId, $reason);
        }, 3));
    }

    /** 유효기간이 지난 묶음 하나를 소멸시킨다. 소멸할 것이 없으면 null */
    public function expireLot(PointLot $lot): ?PointEntry
    {
        return DB::transaction(function () use ($lot) {
            $acc = $this->lock($lot->account_id);
            $lot = PointLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();
            if ($lot->status !== 'active' || ! $lot->expires_at || $lot->expires_at->gt(now())) {
                return null;
            }
            if (! $acc->isActive()) {
                return null;   // 확인 중인 계정의 포인트는 없애지 않는다
            }
            if ($lot->remaining === 0) {
                $lot->update(['status' => 'expired']);

                return null;
            }
            $amount = $lot->remaining;
            $lot->update(['remaining' => 0, 'status' => 'expired']);

            // 같은 묶음이 복구로 되살아났다가 다시 만료될 수 있어 순번을 붙인다 (이중 소멸은 위의 잠금·상태 확인이 막는다)
            return $this->append($acc, 'expire', -$amount, 'expire:lot:'.$lot->id.':'.($acc->last_seq + 1), [$lot->id => -$amount], $lot->origin);
        }, 3);
    }

    /** 유효기간이 지난 묶음을 모두 소멸 (스케줄러). 묶음마다 따로 처리한다 @return int 소멸시킨 묶음 수 */
    public function expireDue(int $limit = 1000): int
    {
        $n = 0;
        foreach (PointLot::where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now())->orderBy('id')->limit($limit)->get() as $lot) {
            $n += $this->expireLot($lot) ? 1 : 0;
        }

        return $n;
    }

    /**
     * 계정 하나를 처음부터 다시 계산해 본다.
     * 잔액 = 묶음 잔량 합 = 원장 합이어야 하고, 순번·해시 체인이 이어져야 한다.
     *
     * @return list<string> 어긋난 점 (비어 있으면 정상)
     */
    public function verify(PointAccount $account): array
    {
        $issues = [];
        $prev = null;
        $seq = 0;
        $running = 0;
        foreach (PointEntry::where('account_id', $account->id)->orderBy('seq')->lazy() as $e) {
            $seq++;
            $running += $e->amount;
            $row = $e->getAttributes();
            $row['created_at'] = $e->created_at->format('Y-m-d H:i:s');
            if ($e->seq !== $seq) {
                $issues[] = "순번이 끊겼어요 (#{$e->id}: {$e->seq}, 기대 {$seq})";
                $seq = $e->seq;
            }
            if ($e->prev_hash !== $prev || self::hashOf($row) !== $e->row_hash) {
                $issues[] = "원장 해시가 맞지 않아요 (#{$e->id})";
            }
            if ($running !== $e->balance_after) {
                $issues[] = "기록된 잔액이 합계와 달라요 (#{$e->id}: {$e->balance_after}, 합계 {$running})";
                $running = $e->balance_after;
            }
            $prev = $e->row_hash;
        }
        if ($account->last_seq !== $seq || $account->last_hash !== $prev) {
            $issues[] = '계정의 마지막 원장 표시가 원장과 달라요';
        }
        if ($account->balance !== $running) {
            $issues[] = "계정 잔액({$account->balance})이 원장 합계({$running})와 달라요";
        }
        $lotSum = (int) PointLot::where('account_id', $account->id)->sum('remaining');
        if ($account->balance !== $lotSum) {
            $issues[] = "계정 잔액({$account->balance})이 묶음 잔량 합({$lotSum})과 달라요";
        }
        $moved = PointEntryLot::whereIn('lot_id', PointLot::where('account_id', $account->id)->select('id'))
            ->selectRaw('lot_id, sum(amount) as s')->groupBy('lot_id')->pluck('s', 'lot_id');
        foreach (PointLot::where('account_id', $account->id)->get(['id', 'remaining']) as $lot) {
            if ((int) ($moved[$lot->id] ?? 0) !== $lot->remaining) {
                $issues[] = "묶음 #{$lot->id} 잔량({$lot->remaining})이 그 묶음의 원장 합계와 달라요";
            }
        }

        return array_slice($issues, 0, 20);
    }

    public static function hashOf(array $row): string
    {
        return hash('sha256', implode('|', [
            $row['prev_hash'] ?? '', $row['account_id'], $row['seq'], $row['type'], $row['amount'], $row['balance_after'],
            $row['idem_key'], $row['subject'] ?? '', $row['reversal_of'] ?? '', $row['actor_id'] ?? '', $row['reason'] ?? '',
            $row['salt'], $row['created_at'],
        ]));
    }

    // ── 내부 ──

    private function lock(int $accountId): PointAccount
    {
        return PointAccount::whereKey($accountId)->lockForUpdate()->firstOrFail();
    }

    /** 반드시 계정을 잠근 트랜잭션 안에서 부른다. @param array<int,int> $lotMoves 묶음 id => 움직인 금액(원장과 같은 부호) */
    private function append(PointAccount $acc, string $type, int $amount, string $idem, array $lotMoves,
        ?string $subject = null, ?int $reversalOf = null, ?int $actorId = null, ?string $reason = null): PointEntry
    {
        $balance = $acc->balance + $amount;
        if ($balance < 0 || array_sum($lotMoves) !== $amount) {
            throw new \LogicException('포인트 원장 기록이 잔액·묶음과 맞지 않습니다.');
        }
        $row = [
            'account_id' => $acc->id, 'seq' => $acc->last_seq + 1, 'type' => $type, 'amount' => $amount, 'balance_after' => $balance,
            'idem_key' => $idem, 'subject' => $subject, 'reversal_of' => $reversalOf, 'actor_id' => $actorId,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 200),
            'salt' => bin2hex(random_bytes(16)), 'prev_hash' => $acc->last_hash, 'created_at' => now()->format('Y-m-d H:i:s'),
        ];
        $row['row_hash'] = self::hashOf($row);
        $entry = PointEntry::create($row);
        foreach ($lotMoves as $lotId => $moved) {
            PointEntryLot::create(['entry_id' => $entry->id, 'lot_id' => $lotId, 'amount' => $moved]);
        }
        $acc->update(['balance' => $balance, 'last_seq' => $row['seq'], 'last_hash' => $row['row_hash']]);

        return $entry;
    }

    /** 이미 처리된 요청이면 그 기록. 같은 키인데 금액이 다르면 거절한다(키 재사용). */
    private function replay(string $idem, int $signedAmount): ?PointEntry
    {
        $done = PointEntry::where('idem_key', $idem)->first();
        if ($done && $done->amount !== $signedAmount) {
            throw new OrderException('이미 다른 금액으로 처리된 요청이에요.', 'point_idem_conflict', 409);
        }

        return $done;
    }

    /** 두 요청이 같은 키로 동시에 들어와 유일 키에 걸린 쪽은, 먼저 끝난 기록을 돌려준다 */
    private function guarded(string $idem, int $signedAmount, \Closure $work): PointEntry
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException $e) {
            return $this->replay($idem, $signedAmount) ?? throw $e;
        }
    }

    private function assertAmount(int $amount): void
    {
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            throw new OrderException('포인트 금액이 올바르지 않아요.', 'point_amount', 422);
        }
    }
}

<?php

namespace App\Services\Points;

use App\Models\PointAnchorBatch;
use App\Models\PointEntry;
use App\Services\Points\Anchor\PointAnchorChain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 유상 포인트 원장을 묶어 해시 하나로 만들고, 그 해시를 체인에 순서대로 적는다.
 *  - 진실의 원천은 DB 다. 체인에는 포인트도 잔액도 개인정보도 없다 — 묶음 번호·해시·줄 수만 올라간다.
 *  - seal: 아직 묶이지 않은 원장 줄 → 머클 루트 → 앞 묶음과 이어 붙인 해시(seal_hash).
 *  - push: 묶음을 번호 순서대로 체인에 보낸다. "보냈다"로 끝내지 않고 체인을 다시 읽어 같은 값이 적혔을 때만 확정한다.
 *  - verify: DB 의 원장으로 해시를 다시 계산해 묶음·체인과 대조한다. 묶인 뒤에 원장을 고치면(해시 체인까지 다시 계산해 넣어도) 여기서 드러난다.
 */
class PointAnchorService
{
    public function __construct(private PointAnchorChain $chain) {}

    /** 아직 묶이지 않은 원장 줄을 묶는다. @return int 새로 만든 묶음 수 */
    public function seal(): int
    {
        return (int) Cache::lock('points:anchor', 600)->block(30, function () {
            $made = 0;
            // 방금 쓰이고 있는 줄은 다음에 묶는다 — 번호가 앞선 줄이 조금 늦게 확정될 수 있다
            $until = now()->subMinutes((int) config('siren.points.anchor.settle_minutes'));
            $max = max(1, (int) config('siren.points.anchor.batch_max'));
            do {
                $rows = PointEntry::whereNull('batch_id')->where('created_at', '<=', $until)->orderBy('id')->limit($max)->get(['id', 'row_hash']);
                if ($rows->isEmpty()) {
                    break;
                }
                DB::transaction(function () use ($rows) {
                    $prev = PointAnchorBatch::orderByDesc('id')->lockForUpdate()->first();
                    $root = self::merkleRoot($rows->pluck('row_hash')->all());
                    $batch = PointAnchorBatch::create([
                        'from_entry_id' => $rows->first()->id, 'to_entry_id' => $rows->last()->id, 'entry_count' => $rows->count(),
                        'merkle_root' => $root, 'seal_hash' => str_repeat('0', 64),
                    ]);
                    $batch->update(['seal_hash' => self::sealHash($prev?->seal_hash, $batch->id, $rows->count(), $root)]);
                    foreach ($rows->pluck('id')->chunk(1000) as $ids) {
                        PointEntry::whereIn('id', $ids)->whereNull('batch_id')->update(['batch_id' => $batch->id]);
                    }
                });
                $made++;
            } while ($rows->count() === $max);

            return $made;
        });
    }

    /**
     * 묶음을 번호 순서대로 체인에 보내고, 체인에 적힌 것을 확인한다. 앞 묶음이 확정되기 전에는 다음 묶음을 보내지 않는다
     * (컨트랙트가 지난 번호를 받지 않으므로, 순서가 뒤집히면 앞 묶음을 영영 적지 못한다).
     *
     * @return array{confirmed:int, sent:int, waiting:int, error:?string}
     */
    public function push(): array
    {
        $done = ['confirmed' => 0, 'sent' => 0, 'waiting' => 0, 'error' => null];
        if (! $this->chain->enabled()) {
            $done['waiting'] = PointAnchorBatch::whereIn('status', ['sealed', 'sent'])->count();

            return $done;
        }

        return Cache::lock('points:anchor', 600)->block(30, function () use ($done) {
            foreach (PointAnchorBatch::whereIn('status', ['sealed', 'sent'])->orderBy('id')->limit(200)->get() as $batch) {
                try {
                    $onChain = $this->chain->rootOf($batch->id);
                    if ($onChain !== null && ! hash_equals($batch->seal_hash, $onChain)) {
                        $batch->update(['status' => 'conflict', 'last_error' => '체인에 다른 해시가 적혀 있어요: '.$onChain]);
                        Log::critical('[포인트 앵커] 체인의 해시가 DB 묶음과 다릅니다', ['batch' => $batch->id, 'db' => $batch->seal_hash, 'chain' => $onChain]);
                        $done['error'] = "묶음 #{$batch->id} 해시 불일치";
                        break;
                    }
                    if ($onChain !== null) {
                        $batch->update([
                            'status' => 'confirmed', 'confirmed_at' => now(), 'last_error' => null,
                            'network' => $this->chain->network(), 'contract' => $this->chain->contract(),
                            'block_number' => $batch->tx_hash ? $this->chain->blockOf($batch->tx_hash) : null,
                        ]);
                        $done['confirmed']++;

                        continue;
                    }
                    // 아직 체인에 없다. 방금 보낸 거래는 조금 기다리고, 오래 안 들어갔으면 다시 보낸다.
                    $resendAfter = now()->subMinutes((int) config('siren.points.anchor.resend_minutes'));
                    if ($batch->status === 'sent' && $batch->sent_at?->gt($resendAfter)) {
                        $done['waiting']++;
                        break;
                    }
                    $tx = $this->chain->publish($batch->id, $batch->seal_hash, $batch->entry_count);
                    $batch->update([
                        'status' => 'sent', 'tx_hash' => $tx, 'sent_at' => now(), 'attempts' => $batch->attempts + 1, 'last_error' => null,
                        'network' => $this->chain->network(), 'contract' => $this->chain->contract(),
                    ]);
                    $done['sent']++;
                    break;
                } catch (Throwable $e) {
                    $batch->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
                    $done['error'] = "묶음 #{$batch->id}: ".$e->getMessage();
                    break;
                }
            }

            return $done;
        });
    }

    /**
     * DB 의 원장으로 묶음을 다시 계산해 대조한다. $withChain 이면 확정된 묶음은 체인도 다시 읽는다.
     *
     * @return list<string> 어긋난 점 (없으면 빈 배열)
     */
    public function verify(bool $withChain = false): array
    {
        $issues = [];
        $prevSeal = null;
        foreach (PointAnchorBatch::orderBy('id')->cursor() as $batch) {
            $hashes = PointEntry::where('batch_id', $batch->id)->orderBy('id')->pluck('row_hash')->all();
            if (count($hashes) !== $batch->entry_count) {
                $issues[] = "묶음 #{$batch->id}: 원장 줄 수가 달라요 (묶을 때 {$batch->entry_count}, 지금 ".count($hashes).')';
            } elseif (self::merkleRoot($hashes) !== $batch->merkle_root) {
                $issues[] = "묶음 #{$batch->id}: 원장 줄이 묶은 뒤에 바뀌었어요 (머클 루트 불일치)";
            }
            if (self::sealHash($prevSeal, $batch->id, $batch->entry_count, $batch->merkle_root) !== $batch->seal_hash) {
                $issues[] = "묶음 #{$batch->id}: 앞 묶음과 이어지지 않아요 (묶음 해시 불일치)";
            }
            if ($withChain && $batch->status === 'confirmed' && $this->chain->enabled() && $batch->network === $this->chain->network()) {
                try {
                    $onChain = $this->chain->rootOf($batch->id);
                    if ($onChain === null || ! hash_equals($batch->seal_hash, $onChain)) {
                        $issues[] = "묶음 #{$batch->id}: 체인에 적힌 해시와 달라요";
                    }
                } catch (Throwable $e) {
                    $issues[] = "묶음 #{$batch->id}: 체인을 읽지 못했어요 ({$e->getMessage()})";
                }
            }
            $prevSeal = $batch->seal_hash;
        }
        // 묶음에 들어간 줄의 해시가 원장 자체의 해시와도 맞는지는 계정 검증(PointLedger::verify)이 본다.

        return $issues;
    }

    /**
     * 원장 한 줄이 묶음에 들어 있다는 증명 경로.
     *
     * @return array{batch:int, root:string, index:int, path:list<array{0:string,1:string}>}|null
     */
    public function proof(PointEntry $entry): ?array
    {
        if (! $entry->batch_id) {
            return null;
        }
        $rows = PointEntry::where('batch_id', $entry->batch_id)->orderBy('id')->pluck('row_hash', 'id');
        $index = array_search($entry->id, $rows->keys()->all(), true);
        $level = array_map(self::leaf(...), $rows->values()->all());
        $path = [];
        for ($i = $index; count($level) > 1; $i = intdiv($i, 2)) {
            $sibling = $i ^ 1;
            if (isset($level[$sibling])) {
                $path[] = [$sibling < $i ? 'L' : 'R', $level[$sibling]];
            }
            $level = self::up($level);
        }

        return ['batch' => (int) $entry->batch_id, 'root' => $level[0], 'index' => $index, 'path' => $path];
    }

    /** @param  list<array{0:string,1:string}>  $path */
    public static function proofRoot(string $rowHash, array $path): string
    {
        $h = self::leaf($rowHash);
        foreach ($path as [$side, $sibling]) {
            $h = $side === 'L' ? self::node($sibling, $h) : self::node($h, $sibling);
        }

        return $h;
    }

    /** 잎과 가지를 다른 머리글로 해시한다(가지를 잎인 척 끼워 넣지 못하게). 짝이 없는 마지막은 그대로 올린다. @param list<string> $rowHashes */
    public static function merkleRoot(array $rowHashes): string
    {
        $level = array_map(self::leaf(...), array_values($rowHashes));
        while (count($level) > 1) {
            $level = self::up($level);
        }

        return $level[0] ?? hash('sha256', '');
    }

    public static function sealHash(?string $prevSeal, int $batch, int $count, string $merkleRoot): string
    {
        return hash('sha256', implode('|', ['siren-point-anchor-v1', $prevSeal ?? str_repeat('0', 64), $batch, $count, $merkleRoot]));
    }

    private static function leaf(string $rowHash): string
    {
        return hash('sha256', "\x00".hex2bin($rowHash));
    }

    private static function node(string $left, string $right): string
    {
        return hash('sha256', "\x01".hex2bin($left).hex2bin($right));
    }

    /** @param list<string> $level */
    private static function up(array $level): array
    {
        $next = [];
        for ($i = 0; $i < count($level); $i += 2) {
            $next[] = isset($level[$i + 1]) ? self::node($level[$i], $level[$i + 1]) : $level[$i];
        }

        return $next;
    }
}

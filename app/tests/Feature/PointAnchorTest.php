<?php

namespace Tests\Feature;

use App\Models\PointAnchorBatch;
use App\Models\PointEntry;
use App\Models\Setting;
use App\Services\Nft\Evm\Abi;
use App\Services\Points\Anchor\KaiaPointAnchor;
use App\Services\Points\Anchor\PointAnchorChain;
use App\Services\Points\PointAnchorService;
use App\Services\Points\PointLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** 유상 포인트 원장 앵커: 묶기 · 체인에 순서대로 적기 · 적힌 것 확인 · 장애 · 위변조 검출 */
class PointAnchorTest extends TestCase
{
    use RefreshDatabase;

    private FakeAnchorChain $chain;

    protected function setUp(): void
    {
        parent::setUp();
        config(['siren.points.anchor.settle_minutes' => 0]);
        $this->chain = new FakeAnchorChain;
        $this->app->instance(PointAnchorChain::class, $this->chain);
    }

    private function anchor(): PointAnchorService
    {
        return app(PointAnchorService::class);
    }

    private function entries(int $n, string $tag): void
    {
        $m = $this->makeMember('0102222'.str_pad((string) crc32($tag) % 10000, 4, '0', STR_PAD_LEFT));
        for ($i = 0; $i < $n; $i++) {
            app(PointLedger::class)->credit($m, 1000, "charge:{$tag}{$i}");
        }
    }

    public function test_seal_groups_unsealed_rows_once_and_chains_batches(): void
    {
        $this->entries(5, 'a');
        $this->assertSame(1, $this->anchor()->seal());
        $this->assertSame(0, $this->anchor()->seal());   // 묶을 것이 없으면 빈 묶음을 만들지 않는다
        $this->entries(3, 'b');
        $this->assertSame(1, $this->anchor()->seal());

        [$b1, $b2] = PointAnchorBatch::orderBy('id')->get()->all();
        $this->assertSame([5, 3], [$b1->entry_count, $b2->entry_count]);
        $this->assertSame(0, PointEntry::whereNull('batch_id')->count());
        $this->assertSame(PointAnchorService::merkleRoot(PointEntry::where('batch_id', $b1->id)->orderBy('id')->pluck('row_hash')->all()), $b1->merkle_root);
        $this->assertSame(PointAnchorService::sealHash(null, $b1->id, 5, $b1->merkle_root), $b1->seal_hash);
        $this->assertSame(PointAnchorService::sealHash($b1->seal_hash, $b2->id, 3, $b2->merkle_root), $b2->seal_hash);
        $this->assertSame([], $this->anchor()->verify());
    }

    public function test_rows_still_settling_are_left_for_the_next_batch_and_big_runs_split(): void
    {
        config(['siren.points.anchor.settle_minutes' => 10, 'siren.points.anchor.batch_max' => 4]);
        $this->entries(6, 'a');
        $this->assertSame(0, $this->anchor()->seal());   // 방금 쓰인 줄
        $this->travel(11)->minutes();
        $this->entries(1, 'b');                          // 이 줄은 아직 이르다
        $this->assertSame(2, $this->anchor()->seal());
        $this->assertSame([4, 2], PointAnchorBatch::orderBy('id')->pluck('entry_count')->all());
        $this->assertSame(1, PointEntry::whereNull('batch_id')->count());
    }

    public function test_every_row_has_a_proof_that_leads_to_the_batch_root(): void
    {
        foreach ([1, 2, 3, 7] as $n) {
            $this->entries($n, 'p'.$n);
            $this->anchor()->seal();
            $batch = PointAnchorBatch::orderByDesc('id')->first();
            foreach ($batch->entries as $e) {
                $proof = $this->anchor()->proof($e);
                $this->assertSame($batch->merkle_root, $proof['root']);
                $this->assertSame($batch->merkle_root, PointAnchorService::proofRoot($e->row_hash, $proof['path']));
                $this->assertNotSame($batch->merkle_root, PointAnchorService::proofRoot(hash('sha256', 'x'), $proof['path']).($n === 1 ? 'x' : ''));
            }
        }
        // 가지 해시를 잎인 척 넣어도 같은 루트가 나오지 않는다 (잎·가지 머리글 분리)
        [$a, $b] = [hash('sha256', 'a'), hash('sha256', 'b')];
        $this->assertNotSame(PointAnchorService::merkleRoot([$a, $b]), PointAnchorService::merkleRoot([PointAnchorService::merkleRoot([$a, $b])]));
    }

    public function test_push_sends_in_order_and_confirms_only_what_the_chain_shows(): void
    {
        $this->entries(2, 'a');
        $this->anchor()->seal();
        $this->entries(2, 'b');
        $this->anchor()->seal();
        [$b1, $b2] = PointAnchorBatch::orderBy('id')->get()->all();

        // 1회차: 첫 묶음만 보낸다. 거래 해시를 받았다고 확정하지 않는다.
        $this->chain->mineImmediately = false;
        $this->assertSame(['confirmed' => 0, 'sent' => 1, 'waiting' => 0, 'error' => null], $this->anchor()->push());
        $this->assertSame(['sent', 'sealed'], [$b1->fresh()->status, $b2->fresh()->status]);
        $this->assertSame([[$b1->id, $b1->seal_hash, 2]], $this->chain->published);

        // 2회차: 아직 블록에 없다 → 기다린다. 다시 보내지도, 다음 묶음을 먼저 보내지도 않는다.
        $this->assertSame(1, $this->anchor()->push()['waiting']);
        $this->assertCount(1, $this->chain->published);

        // 블록에 들어갔다 → 첫 묶음 확정, 이어서 둘째 묶음 전송
        $this->chain->mine();
        $this->assertSame(['confirmed' => 1, 'sent' => 1, 'waiting' => 0, 'error' => null], $this->anchor()->push());
        $b1->refresh();
        $this->assertSame(['confirmed', 'fake-net', '0xanchor', 101], [$b1->status, $b1->network, $b1->contract, $b1->block_number]);
        $this->chain->mine();
        $this->anchor()->push();
        $this->assertSame('confirmed', $b2->fresh()->status);
        $this->assertSame([], $this->anchor()->verify(true));
        $this->assertSame(['confirmed' => 0, 'sent' => 0, 'waiting' => 0, 'error' => null], $this->anchor()->push());   // 할 일이 없으면 체인을 건드리지 않는다
        $this->assertCount(2, $this->chain->published);
    }

    public function test_lost_response_and_dropped_transaction_do_not_duplicate_or_stall(): void
    {
        $this->entries(2, 'a');
        $this->anchor()->seal();
        $batch = PointAnchorBatch::first();

        // 체인에는 적혔는데 응답을 못 받았다 → 다음 회차가 체인을 읽고 확정 (다시 보내지 않는다)
        $this->chain->loseResponse = true;
        $this->assertStringContainsString('응답 없음', $this->anchor()->push()['error']);
        $this->assertSame('sealed', $batch->fresh()->status);
        $this->chain->loseResponse = false;
        $this->assertSame(1, $this->anchor()->push()['confirmed']);
        $this->assertCount(1, $this->chain->published);

        // 보낸 거래가 사라졌다 → 기다렸다가 다시 보낸다
        $this->entries(1, 'b');
        $this->anchor()->seal();
        $second = PointAnchorBatch::orderByDesc('id')->first();
        $this->chain->mineImmediately = false;
        $this->anchor()->push();
        $this->chain->pending = [];   // 멤풀에서 빠짐
        $this->travel(11)->minutes();
        $this->assertSame(1, $this->anchor()->push()['sent']);
        $this->assertSame(2, $second->fresh()->attempts);
        $this->chain->mine();
        $this->anchor()->push();
        $this->assertSame('confirmed', $second->fresh()->status);

        // 체인 장애: 아무것도 바뀌지 않고 오류만 남는다
        $this->entries(1, 'c');
        $this->anchor()->seal();
        $this->chain->down = true;
        $this->assertNotNull($this->anchor()->push()['error']);
        $third = PointAnchorBatch::orderByDesc('id')->first();
        $this->assertSame('sealed', $third->status);
        $this->assertNotNull($third->last_error);
    }

    public function test_chain_holding_a_different_hash_is_flagged_and_stops_the_queue(): void
    {
        $this->entries(1, 'a');
        $this->anchor()->seal();
        $this->entries(1, 'b');
        $this->anchor()->seal();
        $first = PointAnchorBatch::orderBy('id')->first();
        $this->chain->roots[$first->id] = hash('sha256', 'someone else');

        $this->assertStringContainsString('불일치', $this->anchor()->push()['error']);
        $this->assertSame('conflict', $first->fresh()->status);
        $this->assertSame([], $this->chain->published);   // 뒤 묶음도 보내지 않는다
    }

    public function test_verify_catches_rows_changed_after_sealing_even_with_recomputed_hashes(): void
    {
        $this->entries(3, 'a');
        $this->anchor()->seal();
        $this->chain->mineImmediately = true;
        $this->anchor()->push();
        $this->anchor()->push();
        $this->assertSame([], $this->anchor()->verify(true));

        // 금액을 고치고 줄 해시까지 다시 계산해 넣었다 (계정 해시 체인만으로는 못 잡는 경우)
        $row = (array) DB::table('point_entries')->orderBy('id')->first();
        $row['amount'] = 999000;
        DB::table('point_entries')->where('id', $row['id'])->update(['amount' => 999000, 'row_hash' => PointLedger::hashOf($row)]);
        $this->assertStringContainsString('머클 루트 불일치', implode(' ', $this->anchor()->verify()));

        // 묶음 표까지 고쳐 써도 체인의 값과는 달라진다
        $batch = PointAnchorBatch::first();
        $root = PointAnchorService::merkleRoot(PointEntry::where('batch_id', $batch->id)->orderBy('id')->pluck('row_hash')->all());
        $batch->update(['merkle_root' => $root, 'seal_hash' => PointAnchorService::sealHash(null, $batch->id, 3, $root)]);
        $this->assertSame([], $this->anchor()->verify());
        $this->assertStringContainsString('체인에 적힌 해시와 달라요', implode(' ', $this->anchor()->verify(true)));

        // 줄을 통째로 빼도 드러난다
        DB::table('point_entries')->where('id', $row['id'])->update(['batch_id' => null]);
        $this->assertStringContainsString('줄 수가 달라요', implode(' ', $this->anchor()->verify()));
    }

    public function test_with_chain_off_batches_are_only_sealed_and_go_out_later_in_order(): void
    {
        $this->app->forgetInstance(PointAnchorChain::class);
        config(['siren.points.anchor.chain' => \App\Services\Points\Anchor\LocalPointAnchor::class]);   // 환경 변수와 무관하게 '꺼짐'
        $this->entries(2, 'a');
        $this->artisan('points:anchor --seal')->expectsOutputToContain('새 묶음: 1')->expectsOutputToContain('대기 1')->assertExitCode(0);
        $this->assertSame('sealed', PointAnchorBatch::first()->status);
        $this->artisan('points:anchor-verify --chain')->expectsOutputToContain('어긋남 0건')->assertExitCode(0);

        $this->app->instance(PointAnchorChain::class, $this->chain);   // 체인을 켰다
        $this->chain->mineImmediately = true;
        $this->artisan('points:anchor')->assertExitCode(0);
        $this->artisan('points:anchor')->assertExitCode(0);
        $this->assertSame('confirmed', PointAnchorBatch::first()->status);
    }

    public function test_kaia_anchor_reads_and_writes_the_contract_with_the_right_calls(): void
    {
        if (! extension_loaded('gmp')) {
            $this->markTestSkipped('gmp 확장이 없어 서명 테스트는 Docker 에서만 돌린다.');
        }
        config(['siren.nft.kaia.operator_key_file' => $file = storage_path('framework/testing/anchor_key')]);
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, str_repeat('46', 32));
        Setting::put(['kaia_point_anchor_kaia-kairos' => '0x00000000000000000000000000000000000000aa']);
        $seal = hash('sha256', 'seal');
        $calls = [];
        Http::fake(function ($request) use (&$calls, $seal) {
            $calls[] = $body = $request->data();
            $result = match ($body['method']) {
                'eth_call' => '0x'.(str_ends_with($body['params'][0]['data'], str_pad('7', 64, '0', STR_PAD_LEFT)) ? $seal : str_repeat('0', 64)),
                'eth_sendRawTransaction' => '0xtx',
                'eth_getTransactionReceipt' => ['status' => '0x1', 'blockNumber' => '0x10'],
                default => '0x5',
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        });
        $kaia = app(KaiaPointAnchor::class);

        $this->assertNull($kaia->rootOf(8));
        $this->assertSame($seal, $kaia->rootOf(7));
        $this->assertSame('0x00000000000000000000000000000000000000aa', $calls[0]['params'][0]['to']);
        $this->assertStringStartsWith('0x'.Abi::selector('rootOf(uint64)'), $calls[0]['params'][0]['data']);
        $this->assertSame('0xtx', $kaia->publish(7, $seal, 3));
        $estimate = collect($calls)->firstWhere('method', 'eth_estimateGas');
        $this->assertSame('0x'.Abi::selector('anchor(uint64,bytes32,uint64)').str_pad('7', 64, '0', STR_PAD_LEFT).$seal.str_pad('3', 64, '0', STR_PAD_LEFT), $estimate['params'][0]['data']);
        $this->assertSame(16, $kaia->blockOf('0xtx'));
        @unlink($file);
    }

    public function test_admin_screen_lists_batches(): void
    {
        $this->entries(2, 'a');
        $this->anchor()->seal();
        $this->chain->mineImmediately = true;
        $this->anchor()->push();
        $this->anchor()->push();
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'super_admin']));
        $this->get(route('admin.points.index'))->assertOk()->assertSee('체인에 기록됨')->assertSee('fake-net')->assertSee('거래 보기');
    }
}

class FakeAnchorChain implements PointAnchorChain
{
    public array $roots = [];
    public array $pending = [];
    public array $published = [];
    public array $blocks = [];
    public bool $mineImmediately = false;
    public bool $loseResponse = false;
    public bool $down = false;
    private int $height = 100;

    public function enabled(): bool
    {
        return true;
    }

    public function network(): string
    {
        return 'fake-net';
    }

    public function contract(): ?string
    {
        return '0xanchor';
    }

    public function rootOf(int $batch): ?string
    {
        $this->down && throw new RuntimeException('RPC 오류');

        return $this->roots[$batch] ?? null;
    }

    public function publish(int $batch, string $sealHash, int $count): string
    {
        $this->down && throw new RuntimeException('RPC 오류');
        if ($batch <= (max(array_keys($this->roots) ?: [0]))) {
            throw new RuntimeException('execution reverted: OutOfOrder');
        }
        $this->published[] = [$batch, $sealHash, $count];
        $tx = '0xtx'.count($this->published);
        $this->pending[$tx] = [$batch, $sealHash];
        if ($this->mineImmediately || $this->loseResponse) {
            $this->mine();
        }
        $this->loseResponse && throw new RuntimeException('응답 없음 (시간 초과)');

        return $tx;
    }

    public function blockOf(string $txHash): ?int
    {
        return $this->blocks[$txHash] ?? null;
    }

    public function mine(): void
    {
        foreach ($this->pending as $tx => [$batch, $hash]) {
            $this->roots[$batch] = $hash;
            $this->blocks[$tx] = ++$this->height;
        }
        $this->pending = [];
    }
}

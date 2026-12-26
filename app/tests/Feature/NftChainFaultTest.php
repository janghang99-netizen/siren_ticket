<?php

namespace Tests\Feature;

use App\Models\CustomerWallet;
use App\Models\Event;
use App\Models\SeatSection;
use App\Models\TicketToken;
use App\Services\Nft\NftTicketService;
use App\Services\Nft\TicketChain;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** 체인 쪽이 어긋났을 때: 네트워크 전환, 응답 유실, 전송 중 취소 */
class NftChainFaultTest extends TestCase
{
    use RefreshDatabase;

    private FaultyChain $chain;
    private Event $event;
    private SeatSection $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = new FaultyChain;
        $this->app->instance(TicketChain::class, $this->chain);
        $this->event = Event::create(['slug' => 'fault', 'name' => '투어', 'artist' => '아스테리아', 'starts_at' => now()->addDays(20), 'sales_open_at' => now()->subDay(), 'max_per_buyer' => 4]);
        $this->section = SeatSection::create(['event_id' => $this->event->id, 'code' => 'A1', 'name' => 'A1', 'tier' => 'R', 'price' => 1000, 'capacity' => 10, 'ring' => 1, 'start_deg' => 0, 'end_deg' => 30]);
    }

    private function buy(\App\Models\Member $member)
    {
        return app(TicketService::class)->purchase($this->event, $this->section, 1, $member->name, $member->phone, now(), member: $member)->first();
    }

    public function test_transactions_that_never_landed_on_chain_are_found_and_sent_again(): void
    {
        $nft = app(\App\Services\Nft\NftTicketService::class);
        $member = $this->makeMember('01012340031');

        // 발행: 거래 해시는 받았지만 블록에 반영되지 않았다
        $this->chain->dropNext = true;
        $t = $this->buy($member);
        $token = $t->token;
        $this->assertSame('minted', $token->status);
        $this->assertSame(['ok' => 0, 'redo' => 0, 'error' => 0], $nft->verifyChain());   // 방금 보낸 것은 기다린다
        $this->travel(3)->minutes();
        $this->assertSame(1, $nft->verifyChain()['redo']);
        $this->assertSame('pending', $token->fresh()->status);
        $nft->retryPending();
        $this->assertSame('minted', $token->fresh()->status);
        $this->assertSame(strtolower($token->owner_address), strtolower($this->chain->ownerOf($token->token_id)));
        $this->travel(3)->minutes();
        $this->assertSame(['ok' => 1, 'redo' => 0, 'error' => 0], $nft->verifyChain());
        $this->assertSame('minted', $token->fresh()->chain_checked);
        $this->assertSame(['ok' => 0, 'redo' => 0, 'error' => 0], $nft->verifyChain());   // 확인한 것은 다시 읽지 않는다

        // 입장: '사용됨' 거래가 반영되지 않았다
        $nft->checkIn($nft->entryCode($t->fresh()), null, $this->event->id);
        $this->chain->dropNext = true;
        $nft->flushUsed();
        $this->assertNotNull($token->fresh()->used_tx);
        $this->travel(3)->minutes();
        $this->assertSame(1, $nft->verifyChain()['redo']);
        $this->assertNull($token->fresh()->used_tx);
        $nft->flushUsed();
        $this->travel(3)->minutes();
        $this->assertSame(1, $nft->verifyChain()['ok']);
        $this->assertTrue($this->chain->isUsed($token->token_id));
        $this->assertSame('used', $token->fresh()->chain_checked);

        // 소각: 반영되지 않았다
        $t2 = $this->buy($this->makeMember('01012340032'));
        $this->chain->dropNext = true;
        app(TicketService::class)->cancel($t2);
        $tok2 = $t2->token->fresh();
        $this->assertSame('burned', $tok2->status);
        $this->travel(3)->minutes();
        $this->assertSame(1, $nft->verifyChain()['redo']);
        $nft->retryPending();
        $this->assertNull($this->chain->ownerOf($tok2->token_id));
        $this->travel(3)->minutes();
        $nft->verifyChain();
        $this->assertSame('burned', $tok2->fresh()->chain_checked);

        // 체인을 못 읽으면 아무것도 바꾸지 않는다
        $t3 = $this->buy($this->makeMember('01012340033'));
        $this->travel(3)->minutes();
        $this->chain->down = true;
        $this->assertSame(['ok' => 0, 'redo' => 0, 'error' => 1], $nft->verifyChain());
        $this->assertSame('minted', $t3->token->fresh()->status);
    }

    public function test_switching_network_keeps_the_old_wallet_and_its_key(): void
    {
        $member = $this->makeMember('01012340021');
        $t1 = $this->buy($member);
        $testnet = CustomerWallet::where('customer_id', $member->customer_id)->sole();
        $this->assertSame('net-a', $testnet->network);

        // 테스트넷 → 메인넷 전환
        $this->chain->network = 'net-b';
        $t2 = $this->buy($member);

        $wallets = CustomerWallet::where('customer_id', $member->customer_id)->orderBy('id')->get();
        $this->assertSame(['net-a', 'net-b'], $wallets->pluck('network')->all());
        $this->assertSame($testnet->address, $wallets[0]->address);               // 예전 주소 그대로
        $this->assertSame($testnet->secret, $wallets[0]->fresh()->secret);        // 예전 개인키도 그대로
        $this->assertSame($wallets[1]->address, $t2->token->owner_address);
        $this->assertSame($testnet->address, $t1->token->fresh()->owner_address);

        // 같은 네트워크에서 다시 사면 지갑을 새로 만들지 않는다
        $this->buy($member);
        $this->assertSame(2, CustomerWallet::where('customer_id', $member->customer_id)->count());
    }

    public function test_token_minted_on_chain_but_response_lost_is_not_stuck_pending(): void
    {
        $member = $this->makeMember('01012340022');
        $this->chain->loseResponse = true;   // 체인에는 발행되지만 응답을 못 받는다
        $ticket = $this->buy($member);
        $token = $ticket->token;
        // 응답은 못 받았지만 체인에 물어보니 이미 이 고객 지갑에 있다 → 그 자리에서 발행된 것으로 처리한다
        $this->assertSame(strtolower($token->owner_address), strtolower($this->chain->owners[$token->token_id]));
        $this->assertSame('minted', $token->status);
        $this->assertNull($token->mint_tx);   // 놓친 거래의 해시는 모른다

        // 예전 방식으로 대기에 남아 있던 토큰도 재시도에서 풀린다 (다시 보내면 체인이 거절하지만, 이미 내 지갑에 있으므로)
        $this->chain->loseResponse = false;
        $token->update(['status' => 'pending']);
        $this->assertSame(1, app(NftTicketService::class)->retryPending()['mint']);
        $token->refresh();
        $this->assertSame('minted', $token->status);
        $this->assertSame((string) $ticket->id, $token->token_id);   // 번호를 바꾸지 않는다
        $this->assertNull($token->last_error);
        $this->assertSame(1, $this->chain->mintedCount);             // 체인에 두 번 발행되지 않았다
        $this->assertSame(0, app(NftTicketService::class)->retryPending()['mint']);
    }

    public function test_cancel_during_mint_send_keeps_burned_and_retry_burns_on_chain(): void
    {
        $member = $this->makeMember('01012340023');
        $this->chain->down = true;
        $ticket = $this->buy($member);
        $token = $ticket->token;
        $this->assertSame('pending', $token->status);
        $this->chain->down = false;

        // 발행 전송이 체인에 들어간 직후, 응답을 기록하기 전에 취소가 끼어든다
        $nft = app(NftTicketService::class);
        $this->chain->duringMint = fn () => $nft->burn($ticket);
        $this->assertTrue($nft->pushMint($token));

        $token->refresh();
        $this->assertSame('burned', $token->status);       // 취소가 이긴다 — minted 로 되살아나지 않는다
        $this->assertNotNull($token->mint_tx);             // 체인에 발행된 사실은 남긴다
        $this->assertNull($token->burn_tx);

        // 다음 재시도가 체인에서도 소각한다
        $this->assertSame(1, $nft->retryPending()['burn']);
        $this->assertNotNull($token->fresh()->burn_tx);
        $this->assertArrayNotHasKey($token->token_id, $this->chain->owners);
        $this->assertSame(0, TicketToken::where('status', 'pending')->count());
    }
}

class FaultyChain implements TicketChain
{
    public string $network = 'net-a';
    public bool $down = false;
    public bool $loseResponse = false;
    public int $mintedCount = 0;
    /** @var array<string,string> */
    public array $owners = [];
    public ?\Closure $duringMint = null;
    /** @var array<string,bool> */
    public array $used = [];
    public bool $dropNext = false;   // 거래 해시는 돌려주지만 블록에는 반영되지 않는다 (실패·누락)

    private function dropped(): bool
    {
        [$d, $this->dropNext] = [$this->dropNext, false];

        return $d;
    }

    public function isUsed(string $tokenId): bool
    {
        return $this->used[$tokenId] ?? false;
    }

    public function network(): string
    {
        return $this->network;
    }

    public function contract(): string
    {
        return '0x00000000000000000000000000000000000000bb';
    }

    public function createWallet(int $customerId): array
    {
        return ['address' => '0x'.substr(hash('sha256', $this->network.'|'.$customerId), 0, 40), 'secret' => 'key-'.$this->network.'-'.$customerId];
    }

    public function mint(string $tokenId, string $to, string $metadataUri, string $metadataHash): string
    {
        if ($this->down) {
            throw new RuntimeException('RPC down');
        }
        if (isset($this->owners[$tokenId])) {
            throw new RuntimeException('카이아 RPC 오류 (eth_estimateGas): execution reverted');
        }
        if ($this->dropped()) {
            return '0x'.str_repeat('d', 64);
        }
        $this->owners[$tokenId] = $to;
        $this->mintedCount++;
        if ($hook = $this->duringMint) {
            $this->duringMint = null;
            $hook();
        }
        if ($this->loseResponse) {
            throw new RuntimeException('cURL error 28: Operation timed out');
        }

        return '0x'.str_repeat('2', 64);
    }

    public function burn(string $tokenId): string
    {
        if (! $this->dropped()) {
            unset($this->owners[$tokenId]);
        }

        return '0x'.str_repeat('3', 64);
    }

    public function markUsed(string $tokenId): string
    {
        if (! $this->dropped()) {
            $this->used[$tokenId] = true;
        }

        return '0x'.str_repeat('4', 64);
    }

    public function ownerOf(string $tokenId): ?string
    {
        if ($this->down) {
            throw new RuntimeException('RPC down');
        }

        return $this->owners[$tokenId] ?? null;
    }
}

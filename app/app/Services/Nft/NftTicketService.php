<?php

namespace App\Services\Nft;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Ticket;
use App\Models\TicketToken;
use App\Services\OrderException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NFT 티켓: 회원 예매 → 발행, 취소 → 소각, 입장 → 사용 처리.
 *  - 체인 선택: 거주 국가가 체인 제외 국가(설정, 기본은 없음 — 중국 포함 모두 발행)면 로컬 기록만, 아니면 설정된 체인(카이아 등).
 *  - 체인 전송이 실패해도 예매·취소·입장은 막지 않는다 → 토큰을 pending/오류로 남기고 nft:retry 가 다시 보낸다.
 *  - 입장 코드는 30초마다 바뀌는 서명 값이라 캡처로는 못 들어가고, 한 번 검표하면 다시 못 쓴다.
 *  - 메타데이터에는 공연·좌석만 넣는다 (체인은 지울 수 없다).
 */
class NftTicketService
{
    private const ENTRY_WINDOW = 30;

    public function __construct(private TicketChain $chain, private LocalTicketChain $local) {}

    /** 이 티켓을 기록할 체인 */
    public function chainFor(Ticket $ticket): TicketChain
    {
        $residence = $ticket->member?->residence_country;

        return in_array($residence, (array) config('siren.nft.offchain_residence', []), true) ? $this->local : $this->chain;
    }

    public function chainByNetwork(string $network): TicketChain
    {
        return $network === $this->local->network() ? $this->local : $this->chain;
    }

    /**
     * 고객 지갑 — 체인(네트워크)마다 하나. 개인키는 암호화해 저장 — 운영 단계에서는 KMS 로 옮긴다.
     * 네트워크가 바뀌어도(테스트넷 → 메인넷) 예전 지갑은 그대로 둔다: 덮어쓰면 예전 체인에 발행된 토큰의 주소·키를 잃는다.
     */
    public function walletFor(Customer $customer, TicketChain $chain): CustomerWallet
    {
        $find = fn () => CustomerWallet::where('customer_id', $customer->id)->where('network', $chain->network())->first();
        if ($wallet = $find()) {
            return $wallet;
        }
        $made = $chain->createWallet($customer->id);
        try {
            return CustomerWallet::create(['customer_id' => $customer->id, 'network' => $chain->network(), 'address' => $made['address'], 'secret' => $made['secret']]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;   // 같은 고객의 동시 요청이 먼저 만들었다
        }
    }

    /** 회원 티켓만 발행 (비회원 시절 티켓·관리자 발급분은 토큰 없음) */
    public function mint(Ticket $ticket): ?TicketToken
    {
        $ticket->loadMissing('member', 'customer', 'token');
        if (! $ticket->member_id || ! $ticket->customer_id || $ticket->status !== 'paid' || $ticket->token) {
            return $ticket->token;
        }
        $chain = $this->chainFor($ticket);
        $wallet = $this->walletFor($ticket->customer, $chain);
        $hash = hash('sha256', json_encode($this->metadata($ticket), JSON_UNESCAPED_UNICODE));

        $token = TicketToken::create([
            'ticket_id' => $ticket->id, 'network' => $chain->network(), 'contract' => $chain->contract(),
            'token_id' => (string) $ticket->id, 'owner_address' => $wallet->address, 'status' => 'pending', 'transferable' => false,
            'metadata_hash' => $hash,
        ]);
        $this->pushMint($token);

        return $token->fresh();
    }

    /** 체인에 발행 전송 (실패하면 pending 으로 두고 오류를 남긴다) */
    public function pushMint(TicketToken $token): bool
    {
        // 같은 토큰을 두 곳에서 동시에 보내지 않는다. 예매·양도 요청이 전송하는 사이에 매분 도는 재시도(nft:retry)가
        // 아직 pending 인 같은 토큰을 집어 한 번 더 보내면, 두 번째 거래는 체인에서 실패하고 그 실패한 해시가 mint_tx 를 덮어쓴다.
        $lock = Cache::lock('nft:mint:'.$token->id, 120);
        if (! $lock->get()) {
            return false;   // 다른 쪽이 보내는 중 — 실패하면 다음 재시도가 다시 집는다
        }
        try {
            if ($token->refresh()->status !== 'pending') {
                return true;   // 잠금을 기다리는 사이 이미 발행됨
            }
            $chain = $this->chainByNetwork($token->network);
            $tx = $this->sendMint($token, $chain);
            $attrs = ['mint_tx' => $tx ?? $token->mint_tx, 'minted_at' => now(), 'last_error' => null, 'contract' => $token->contract ?: $chain->contract()];
            // 보내는 사이에 취소(소각)됐으면 상태는 burned 로 두고 발행 기록만 남긴다 → 재시도가 소각을 이어서 보낸다.
            // (여기서 minted 로 덮으면 취소한 티켓의 토큰이 체인에 살아남는다.)
            if (TicketToken::whereKey($token->id)->where('status', 'pending')->update(['status' => 'minted'] + $attrs) === 0) {
                TicketToken::whereKey($token->id)->update($attrs);
            }
            $token->refresh();

            return true;
        } catch (Throwable $e) {
            $token->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            report($e);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * 발행 전송. 실패했는데 그 번호가 체인에 이미 다른 지갑 소유로 있으면 번호를 바꿔 한 번 더 보낸다.
     * (토큰 번호는 기본이 티켓 ID 라서, DB 를 새로 만들거나 옮기면 예전에 발행한 번호와 겹칠 수 있다 — 그러면 재시도해도 영원히 실패한다.)
     *
     * @return ?string 트랜잭션 해시. null = 보내지 않았다 — 이 번호가 이미 이 고객 지갑에 발행돼 있다(앞선 전송의 응답만 놓친 경우).
     *                 그때 다시 보내면 체인이 영원히 거절하므로(AlreadyMinted), 발행된 것으로 처리해야 대기에서 빠져나온다.
     */
    private function sendMint(TicketToken $token, TicketChain $chain): ?string
    {
        try {
            return $chain->mint($token->token_id, $token->owner_address, route('nft.metadata', $token->token_id), $token->metadata_hash);
        } catch (Throwable $e) {
            try {
                $owner = $chain->ownerOf($token->token_id);
            } catch (Throwable) {
                throw $e;   // 체인에 물어볼 수 없으면 건드리지 않는다 (다음 재시도에서 다시 본다)
            }
            if ($owner === null) {
                throw $e;   // 없는 번호 — 다른 이유로 실패했다
            }
            if (strtolower($owner) === strtolower((string) $token->owner_address)) {
                return null;
            }
            // 다른 지갑이 갖고 있다 → 티켓 번호(무작위 문자열)에서 만든 60비트 숫자로 바꿔 한 번 더. DB 를 새로 만들어도 다시 겹치지 않는다
            $token->loadMissing('ticket');
            $token->update(['token_id' => (string) hexdec(substr(hash('sha256', "token|{$token->network}|{$token->contract}|{$token->ticket->ticket_no}"), 0, 15))]);

            return $chain->mint($token->token_id, $token->owner_address, route('nft.metadata', $token->token_id), $token->metadata_hash);
        }
    }

    public function burn(Ticket $ticket): void
    {
        $token = TicketToken::where('ticket_id', $ticket->id)->whereIn('status', ['minted', 'pending'])->first();
        if (! $token) {
            return;
        }
        $wasMinted = $token->status === 'minted';
        $token->update(['status' => 'burned', 'burned_at' => now()]);
        if ($wasMinted) {
            $this->pushBurn($token);
        }
    }

    /**
     * 양도: 지금 토큰을 소각하고, 티켓의 새 주인 지갑에 새 토큰을 발행한다 (티켓의 회원·고객을 바꾼 뒤에 부른다).
     * 컨트랙트는 양도 불가라 전송이 아니라 소각 + 재발행이다. 새 토큰 번호는 티켓 번호와 양도 차수에서 만든다.
     *
     * @return array{0:?TicketToken, 1:?TicketToken} [소각한 토큰, 새 토큰] — 토큰이 없던 티켓이면 둘 다 null
     */
    public function reissue(Ticket $ticket): array
    {
        $ticket->loadMissing('member', 'customer');
        $old = TicketToken::where('ticket_id', $ticket->id)->whereIn('status', ['minted', 'pending'])->latest('id')->first();
        if (! $old || ! $ticket->member_id || ! $ticket->customer_id || $ticket->status !== 'paid') {
            return [null, null];
        }
        $this->burn($ticket);

        $chain = $this->chainFor($ticket);
        $wallet = $this->walletFor($ticket->customer, $chain);
        $round = TicketToken::where('ticket_id', $ticket->id)->count();
        $new = TicketToken::create([
            'ticket_id' => $ticket->id, 'network' => $chain->network(), 'contract' => $chain->contract(),
            // 60비트 숫자 — 예매 때 쓰는 번호(티켓 ID)나 다른 티켓의 재발행 번호와 겹치지 않는다
            'token_id' => (string) hexdec(substr(hash('sha256', "transfer|{$chain->network()}|{$chain->contract()}|{$ticket->ticket_no}|{$round}"), 0, 15)),
            'owner_address' => $wallet->address, 'status' => 'pending', 'transferable' => false,
            'metadata_hash' => hash('sha256', json_encode($this->metadata($ticket), JSON_UNESCAPED_UNICODE)),
        ]);
        $this->pushMint($new);

        return [$old->fresh(), $new->fresh()];
    }

    public function pushBurn(TicketToken $token): bool
    {
        try {
            $token->update(['burn_tx' => $this->chainByNetwork($token->network)->burn($token->token_id), 'last_error' => null]);

            return true;
        } catch (Throwable $e) {
            $token->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            report($e);

            return false;
        }
    }

    public function pushUsed(TicketToken $token): bool
    {
        try {
            $token->update(['used_tx' => $this->chainByNetwork($token->network)->markUsed($token->token_id), 'last_error' => null]);

            return true;
        } catch (Throwable $e) {
            $token->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            report($e);

            return false;
        }
    }

    /**
     * 체인 전송을 못 한 것들 다시 보내기 (스케줄러). 발행이 늦게 된 경우 소각·입장 표시도 이어서 보낸다.
     *
     * @return array{mint:int, burn:int, used:int}
     */
    public function retryPending(int $limit = 50): array
    {
        $done = ['mint' => 0, 'burn' => 0, 'used' => 0];
        foreach (TicketToken::where('status', 'pending')->limit($limit)->get() as $t) {
            $done['mint'] += (int) $this->pushMint($t);
        }
        foreach (TicketToken::where('status', 'burned')->whereNull('burn_tx')->whereNotNull('mint_tx')->limit($limit)->get() as $t) {
            $done['burn'] += (int) $this->pushBurn($t);
        }
        foreach (TicketToken::where('status', 'used')->whereNull('used_tx')->whereNull('mint_tx')->limit($limit)->get() as $t) {
            $done['mint'] += (int) $this->pushMintOnly($t);
        }
        $done['used'] = $this->flushUsed();

        return $done;
    }

    /**
     * 보낸 거래가 체인에 실제로 반영됐는지 다시 읽어 확인한다 (스케줄러).
     * 거래 해시를 받았다고 끝난 것이 아니다 — 블록에서 실패하거나 사라질 수 있다. 반영이 안 됐으면 다시 보내도록 되돌린다.
     *
     * @return array{ok:int, redo:int, error:int}
     */
    public function verifyChain(int $limit = 200): array
    {
        $done = ['ok' => 0, 'redo' => 0, 'error' => 0];
        $tokens = TicketToken::whereIn('status', ['minted', 'burned', 'used'])
            ->where('network', '!=', $this->local->network())
            ->where(fn ($w) => $w->whereNull('chain_checked')->orWhereColumn('chain_checked', '!=', 'status'))
            ->where('updated_at', '<=', now()->subMinutes(2))   // 방금 보낸 거래는 블록에 들어갈 시간을 준다
            ->orderBy('id')->limit($limit)->get();
        foreach ($tokens as $token) {
            try {
                $chain = $this->chainByNetwork($token->network);
                $owner = $chain->ownerOf($token->token_id);
                $mine = $owner !== null && strtolower($owner) === strtolower((string) $token->owner_address);
                $redo = match (true) {
                    // 발행: 체인에서 이 고객 지갑이 갖고 있어야 한다
                    $token->status === 'minted' => $mine ? null : ['status' => 'pending'],
                    // 소각: 체인에 없어야 한다 (소각 거래를 아직 못 보낸 것은 retryPending 몫)
                    $token->status === 'burned' => $token->burn_tx === null || $owner === null ? null : ['burn_tx' => null],
                    // 입장: 발행돼 있고 '사용됨'이 찍혀 있어야 한다
                    $token->used_tx === null => null,
                    ! $mine => ['mint_tx' => null, 'used_tx' => null],
                    method_exists($chain, 'isUsed') && ! $chain->isUsed($token->token_id) => ['used_tx' => null],
                    default => null,
                };
                if ($redo === null) {
                    if ($token->status === 'burned' && $token->burn_tx === null || $token->status === 'used' && $token->used_tx === null) {
                        continue;   // 아직 보내는 중 — 확인은 다음에
                    }
                    $token->update(['chain_checked' => $token->status]);
                    $done['ok']++;

                    continue;
                }
                // 상태 조건을 붙여 고친다 — 그 사이 취소·입장으로 상태가 바뀌었으면 건드리지 않는다
                TicketToken::whereKey($token->id)->where('status', $token->status)
                    ->update($redo + ['chain_checked' => null, 'last_error' => '체인에 반영되지 않아 다시 보냅니다']);
                Log::warning('[NFT] 체인에 반영되지 않은 거래를 다시 보냅니다', ['token' => $token->id, 'status' => $token->status, 'redo' => array_keys($redo)]);
                $done['redo']++;
            } catch (Throwable $e) {
                $done['error']++;   // 체인을 못 읽었다 — 아무것도 바꾸지 않고 다음에 다시 본다
            }
        }

        return $done;
    }

    /** 발행 전에 입장한 토큰: 상태는 used 로 두고 발행만 보낸다 */
    private function pushMintOnly(TicketToken $token): bool
    {
        try {
            $chain = $this->chainByNetwork($token->network);
            $token->update(['mint_tx' => $this->sendMint($token, $chain) ?? $token->mint_tx,
                'minted_at' => now(), 'contract' => $token->contract ?: $chain->contract(), 'last_error' => null]);

            return true;
        } catch (Throwable $e) {
            $token->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);

            return false;
        }
    }

    /** ERC-721 메타데이터 (공개) — 개인정보 없음 */
    public function metadata(Ticket $ticket): array
    {
        $ticket->loadMissing('event', 'section');
        $e = $ticket->event;

        return [
            'name' => "{$e->artist} · {$ticket->seatLabel()}",
            'description' => "{$e->name} — {$e->venue} ".$e->starts_at->format('Y.m.d H:i').'. SIREN 공식 좌석 티켓 (양도 불가).',
            'image' => route('nft.image', $ticket->id),
            'external_url' => route('concerts.show', $e),
            'attributes' => [
                ['trait_type' => 'Artist', 'value' => $e->artist],
                ['trait_type' => 'Event', 'value' => $e->name],
                ['trait_type' => 'Date', 'value' => $e->starts_at->format('Y-m-d')],
                ['trait_type' => 'Venue', 'value' => (string) $e->venue],
                ['trait_type' => 'Tier', 'value' => $ticket->section->tier],
                ['trait_type' => 'Section', 'value' => $ticket->section->code],
                ['trait_type' => 'Row', 'value' => $ticket->row_no],
                ['trait_type' => 'Seat', 'value' => $ticket->seat_no],
                ['trait_type' => 'Transferable', 'value' => 'No'],
            ],
        ];
    }

    /** 입장 코드: 티켓번호 + 30초 창 + 서명. 화면이 25초마다 새로 받아 간다. */
    public function entryCode(Ticket $ticket, ?int $now = null): string
    {
        $window = intdiv($now ?? time(), self::ENTRY_WINDOW);

        return "SIREN1.{$ticket->ticket_no}.{$window}.".$this->sign($ticket->ticket_no, $window);
    }

    /**
     * 검표: 서명·시간 창·공연·토큰 상태 확인 후 한 번만 입장 처리.
     * DB 에서 바로 확정하고(중복 입장은 행 잠금이 막는다) 블록체인 ‘사용됨’ 기록은 하지 않는다 —
     * 게이트 여러 곳이 동시에 찍어도 기다리지 않게 flushUsed() 가 응답 뒤·스케줄러에서 한 줄로 보낸다.
     *
     * @param  int|null  $eventId  검표원이 고른 공연 (다른 공연 티켓은 거절)
     */
    public function checkIn(string $code, ?int $now = null, ?int $eventId = null, ?int $byUserId = null, ?string $gate = null): Ticket
    {
        $parts = explode('.', trim($code));
        if (count($parts) !== 4 || $parts[0] !== 'SIREN1') {
            throw new OrderException('SIREN 입장 코드가 아니에요.', 'bad_code');
        }
        [, $ticketNo, $window, $sig] = $parts;
        $current = intdiv($now ?? time(), self::ENTRY_WINDOW);
        if (! ctype_digit($window) || ! in_array((int) $window, [$current, $current - 1], true)) {
            throw new OrderException('만료된 입장 코드예요. 팬 화면을 새로 열어 달라고 해 주세요. (캡처 화면일 수 있어요)', 'expired_code');
        }
        if (! hash_equals($this->sign($ticketNo, (int) $window), $sig)) {
            throw new OrderException('위조된 입장 코드예요.', 'forged_code');
        }

        return DB::transaction(function () use ($ticketNo, $eventId, $byUserId, $gate) {
            $ticket = Ticket::with(['event', 'section', 'token'])->where('ticket_no', $ticketNo)->lockForUpdate()->first();
            if (! $ticket) {
                throw new OrderException('없는 티켓이에요.', 'not_found');
            }
            if ($eventId && $ticket->event_id !== $eventId) {
                throw new OrderException("다른 공연 티켓이에요 — {$ticket->event->artist} ".$ticket->event->starts_at->format('m.d H:i'), 'wrong_event');
            }
            if ($ticket->event->isCancelled()) {
                throw new OrderException('취소된 공연의 티켓이에요.', 'cancelled');
            }
            if ($ticket->status === 'used') {
                $where = $ticket->checked_in_gate ? " · {$ticket->checked_in_gate}" : '';
                throw new OrderException('이미 입장한 티켓이에요 ('.$ticket->checked_in_at?->format('H:i:s')." 입장{$where})", 'already_used', 409);
            }
            if ($ticket->status !== 'paid' || ($ticket->token && ! in_array($ticket->token->status, ['minted', 'pending'], true))) {
                throw new OrderException('쓸 수 없는 티켓이에요 (취소·소각됨).', 'invalid');
            }
            $ticket->update(['status' => 'used', 'checked_in_at' => now(), 'checked_in_by' => $byUserId, 'checked_in_gate' => $gate]);
            $ticket->token?->update(['status' => 'used', 'used_at' => now()]);

            return $ticket;
        });
    }

    /**
     * 입장한 토큰의 블록체인 ‘사용됨’ 기록을 한 줄로 차례대로 보낸다 (검표 응답 뒤 + 매분 스케줄러).
     * 이미 누가 보내는 중이면(잠금) 바로 돌아간다 — 그쪽이 이어서 보내고, 남은 건 다음 스케줄러가 보낸다.
     * 발행 기록이 아직 없는 토큰은 retryPending() 이 발행부터 보낸다.
     */
    public function flushUsed(int $limit = 300): int
    {
        $lock = Cache::lock('nft:flush-used', 300);
        if (! $lock->get()) {
            return 0;
        }
        $sent = 0;
        $tried = [];
        try {
            while ($sent < $limit) {
                $batch = TicketToken::where('status', 'used')->whereNull('used_tx')->whereNotNull('mint_tx')
                    ->whereNotIn('id', $tried ?: [0])->orderBy('used_at')->limit(25)->get();
                if ($batch->isEmpty()) {
                    break;
                }
                foreach ($batch as $t) {
                    $tried[] = $t->id;
                    if (! $this->pushUsed($t)) {
                        return $sent;   // 체인이 안 받으면 멈추고 다음 차례에 다시
                    }
                    $sent++;
                }
            }
        } finally {
            $lock->release();
        }

        return $sent;
    }

    /** 공연별 입장 현황 (검표 화면) */
    public function entryStats(int $eventId): array
    {
        $row = Ticket::where('event_id', $eventId)->whereIn('status', ['paid', 'used'])
            ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'used' THEN 1 ELSE 0 END) AS entered")->first();

        return ['entered' => (int) $row?->entered, 'total' => (int) $row?->total];
    }

    private function sign(string $ticketNo, int $window): string
    {
        return substr(hash_hmac('sha256', "entry|{$ticketNo}|{$window}", (string) config('app.key')), 0, 16);
    }
}

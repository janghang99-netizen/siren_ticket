<?php

namespace App\Services\Points\Anchor;

use App\Models\Setting;
use App\Services\Nft\Evm\Abi;
use App\Services\Nft\Evm\Hex;
use App\Services\Nft\KaiaTicketChain;
use RuntimeException;

/** 카이아의 SirenAnchor 컨트랙트. 티켓 NFT 와 같은 운영사 키·같은 nonce 잠금을 쓴다(수수료도 운영사 부담). */
class KaiaPointAnchor implements PointAnchorChain
{
    public function __construct(private KaiaTicketChain $kaia) {}

    public function enabled(): bool
    {
        return true;
    }

    public function network(): string
    {
        return $this->kaia->network();
    }

    public function contract(): ?string
    {
        return ((string) (config('siren.points.anchor.contract') ?: Setting::query()->whereKey('kaia_point_anchor_'.$this->network())->value('value'))) ?: null;
    }

    public function rootOf(int $batch): ?string
    {
        $hex = strtolower(Hex::strip($this->kaia->callAt($this->address(), Abi::call('rootOf(uint64)', [['uint256', $batch]]))));
        if (strlen($hex) !== 64) {
            throw new RuntimeException('앵커 컨트랙트가 알 수 없는 값을 돌려줬어요.');
        }

        return trim($hex, '0') === '' ? null : $hex;
    }

    public function publish(int $batch, string $sealHash, int $count): string
    {
        return $this->kaia->transact($this->address(), Abi::call('anchor(uint64,bytes32,uint64)', [['uint256', $batch], ['bytes32', $sealHash], ['uint256', $count]]));
    }

    public function blockOf(string $txHash): ?int
    {
        $r = $this->kaia->receipt($txHash);

        return $r && ($r['status'] ?? null) === '0x1' ? Hex::toInt($r['blockNumber']) : null;
    }

    private function address(): string
    {
        return $this->contract() ?? throw new RuntimeException('앵커 컨트랙트 주소가 없어요. php artisan points:anchor-deploy 를 먼저 실행하세요.');
    }
}

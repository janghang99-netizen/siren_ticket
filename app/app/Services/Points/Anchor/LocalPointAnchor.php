<?php

namespace App\Services\Points\Anchor;

use RuntimeException;

/** 체인에 올리지 않는다 — 묶음과 해시만 DB 에 만들어 둔다. 나중에 체인을 켜면 밀린 묶음이 순서대로 올라간다. */
class LocalPointAnchor implements PointAnchorChain
{
    public function enabled(): bool
    {
        return false;
    }

    public function network(): string
    {
        return 'local';
    }

    public function contract(): ?string
    {
        return null;
    }

    public function rootOf(int $batch): ?string
    {
        return null;
    }

    public function publish(int $batch, string $sealHash, int $count): string
    {
        throw new RuntimeException('체인 앵커가 꺼져 있어요.');
    }

    public function blockOf(string $txHash): ?int
    {
        return null;
    }
}

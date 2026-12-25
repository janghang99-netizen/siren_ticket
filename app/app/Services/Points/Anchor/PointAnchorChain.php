<?php

namespace App\Services\Points\Anchor;

/** 원장 묶음 해시를 적어 둘 바깥 체인. 구현은 config/siren.php 의 points.anchor.chain 으로 고른다. */
interface PointAnchorChain
{
    /** 체인에 실제로 올리나 (false 면 DB 에만 묶어 둔다) */
    public function enabled(): bool;

    public function network(): string;

    public function contract(): ?string;

    /** 체인에 적힌 그 묶음의 해시(0x 없는 64자) — 아직 없으면 null */
    public function rootOf(int $batch): ?string;

    /** 묶음 해시를 적는 거래를 보내고 거래 해시를 돌려준다 */
    public function publish(int $batch, string $sealHash, int $count): string;

    /** 거래가 들어간 블록 번호 — 아직 블록에 없거나 실패했으면 null */
    public function blockOf(string $txHash): ?int;
}

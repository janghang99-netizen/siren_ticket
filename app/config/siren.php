<?php

use App\Services\Payments\MockCardGateway;
use App\Services\Payments\PosGateway;

return [
    // 개발·테스트 서버: 검색 엔진(구글·네이버 등)에 수집·노출되지 않게 (robots.txt 전체 차단 + noindex 헤더·메타)
    'noindex' => (bool) env('SITE_NOINDEX', false),

    // 결제수단 => 환불 구현. 여기 없는 결제수단은 주문 생성 시 거부된다.
    'gateways' => [
        'card' => MockCardGateway::class,
        'pos_cash' => PosGateway::class,
        'pos_transfer' => PosGateway::class,
        'pos_card' => PosGateway::class,
    ],

    // POS 전용 결제수단 (고객 온라인 주문에서는 사용 불가)
    'pos_methods' => ['pos_cash', 'pos_transfer', 'pos_card'],

    // 미결제 주문 만료(분) — 재고·캐파 점유 해제. 인터미션 135건 캐파가 미결제로 잠기는 걸 막는다.
    'pending_ttl_minutes' => (int) env('SIREN_PENDING_TTL', 10),

    // 매장 보드: 수령완료 주문을 몇 분간 더 보여줄지 (원본 5분 → 실수 되돌리기 위해 10분)
    'board_picked_up_minutes' => 10,   // 이 시간 안에는 '건네줬어요' 를 되돌릴 수 있다

    'webhook_timeout' => 5,

    // 휴대폰 인증 문자: log(개발 — 화면에 번호 표시) / 발송사 연동 시 그 이름으로 바꾸고 SmsSender 를 바인딩
    'sms_driver' => env('SIREN_SMS_DRIVER', 'log'),
    // 개발용 인증번호를 화면에 보여 줄지. 기본은 내 PC(local)·테스트에서만 켜진다.
    // 외부에서 열리는 서버에서 켜면 누구나 남의 번호로 인증할 수 있으니, 꼭 필요할 때만 SIREN_SHOW_DEV_CODES=true 로 켠다.
    'show_dev_codes' => (bool) env('SIREN_SHOW_DEV_CODES', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    // 매장이 '다 됐어요' 를 누르면 손님에게 준비 완료 문자 (주문 한 건에 한 번)
    'notify_ready_sms' => (bool) env('SIREN_NOTIFY_READY_SMS', true),

    // 혜택 원장 머클 루트를 올릴 곳. 체인이 정해지면 BlockchainAnchor 구현으로 교체
    'blockchain_anchor' => \App\Services\Benefits\LocalAnchor::class,

    // 예약 작업(cron)을 걸 수 없는 호스팅에서만 true — 방문이 있을 때 응답 뒤에 밀린 예약 작업을 돌린다 (App\Http\Middleware\WebCron)
    'web_cron' => (bool) env('SIREN_WEB_CRON', false),

    // NFT 티켓: 체인 구현과 컨트랙트 주소. 체인이 정해지면 TicketChain 구현으로 바꾼다
    'nft' => [
        // local(체인에 안 올림) / kaia
        'chain' => env('SIREN_NFT_CHAIN', 'local') === 'kaia' ? \App\Services\Nft\KaiaTicketChain::class : \App\Services\Nft\LocalTicketChain::class,
        'local_contract' => '0x5152454e00000000000000000000000000000001',
        // 거주 국가가 여기 있으면 체인에 올리지 않고 서버에만 기록한다. 지금은 비워 둔다 = 모든 나라(중국 포함) 체인 발행.
        // 특정 나라를 다시 빼려면 국가 코드를 넣는다 (예: ['CN']).
        'offchain_residence' => [],
        'kaia' => [
            'network' => env('SIREN_KAIA_NETWORK', 'kaia-kairos'),
            'rpc' => env('SIREN_KAIA_RPC', 'https://public-en-kairos.node.kaia.io'),
            'chain_id' => (int) env('SIREN_KAIA_CHAIN_ID', 1001),
            'contract' => env('SIREN_KAIA_CONTRACT'),   // 비우면 nft:deploy 가 저장한 주소
            'operator_key_file' => storage_path('app/.kaia_operator_key'),
            'explorer' => env('SIREN_KAIA_EXPLORER', 'https://kairos.kaiascan.io'),
        ],
    ],

    // 티켓 양도 (운영사 경유 선물하기): 회원 → 회원, 무상. 기존 NFT 소각 → 받는 사람 지갑에 재발행
    'ticket_transfer' => [
        'enabled' => (bool) env('SIREN_TICKET_TRANSFER', true),
        'max_per_ticket' => (int) env('SIREN_TICKET_TRANSFER_MAX', 1),          // 티켓 한 장을 몇 번까지 양도할 수 있나 (1 = 받은 티켓은 다시 못 넘김)
        'cutoff_hours' => (int) env('SIREN_TICKET_TRANSFER_CUTOFF_HOURS', 3),   // 공연 시작 몇 시간 전까지
    ],

    // 유상 포인트 (카드로 충전해 사이트 안에서 쓰는 선불 포인트). 기본은 꺼 둔다 — 결제대행사 연동·환불·약관이 모두 준비된 뒤에 켠다.
    // 한도 숫자의 근거: 전자금융거래법 시행령 제15조 제5항(등록 면제: 발행잔액 30억 원·연간 총발행액 500억 원, 둘 다 미만).
    'points' => [
        'enabled' => (bool) env('SIREN_POINTS', false),
        'exempt_balance_cap' => 3_000_000_000,
        'exempt_yearly_cap' => 50_000_000_000,
        'warn_percents' => [60, 80],                                             // 한도의 몇 %에서 알릴지
        'block_percent' => (int) env('SIREN_POINTS_BLOCK_PERCENT', 90),          // 몇 %에서 신규 충전을 스스로 막을지
        'hold_cap' => (int) env('SIREN_POINTS_HOLD_CAP', 500_000),               // 회원 한 명이 보유할 수 있는 최대 포인트
        'valid_years' => (int) env('SIREN_POINTS_VALID_YEARS', 5),               // 충전일부터 유효기간
        'restore_grace_days' => (int) env('SIREN_POINTS_RESTORE_GRACE_DAYS', 30), // 만료된 묶음으로 취소 복구될 때 주는 유예 기간
        // 환급 수수료 (충전 건마다 계산). 포인트 약관(policies/points)의 숫자와 같아야 한다 — 바꾸면 약관도 같이 바꿀 것
        'refund' => [
            'free_days' => 7,                 // 충전 후 이 기간 안이면 남은 금액은 수수료 없음
            'fee_percent' => 10,              // 그 밖의 환급 수수료 (%)
            'fee_percent_large' => 5,         // 큰 충전 건(large_amount 초과)의 환급 수수료 (%)
            'large_amount' => 50_000,
            'payout_business_days' => 3,      // 신청일부터 이 영업일 안에 입금 (약관에 적는 기한)
            'free_used_percent' => 60,        // 충전 건의 이만큼 이상 썼으면 남은 금액은 수수료 없음
            'free_used_percent_small' => 80,  // 소액 충전 건(small_amount 이하)의 기준
            'small_amount' => 10_000,
        ],
        // 원장 앵커: 원장 줄을 묶어 해시 하나를 체인에 적는다(포인트·잔액·개인정보는 올리지 않는다). local = 묶기만 하고 체인에는 안 올림
        'anchor' => [
            'chain' => env('SIREN_POINTS_ANCHOR', 'local') === 'kaia' ? \App\Services\Points\Anchor\KaiaPointAnchor::class : \App\Services\Points\Anchor\LocalPointAnchor::class,
            'contract' => env('SIREN_POINTS_ANCHOR_CONTRACT'),   // 비우면 points:anchor-deploy 가 저장한 주소 (네트워크는 nft.kaia 설정을 같이 쓴다)
            'settle_minutes' => 10,     // 쓰인 지 이만큼 지난 줄만 묶는다
            'resend_minutes' => 10,     // 보낸 거래가 이만큼 지나도 체인에 없으면 다시 보낸다
            'batch_max' => 50_000,      // 묶음 하나에 넣는 최대 줄 수
        ],
    ],

    // 페이레터 결제내역 조회 (판매자 정산 보고서 — 카드결제 기준 정산). 원본 btcs/config.php 의 PAYLETTER_* 와 같은 뜻.
    // 키·가맹점 ID 는 .env 에만 넣는다 (git 금지). 온라인 가맹점 2개는 사이트 공용 → 그 업체 주문번호인 줄만 저장,
    // 매장 카드단말기 가맹점은 PAYLETTER_TERMINAL_STORE(매장 코드)의 것으로 전부 저장한다.
    'payletter' => [
        'url' => rtrim((string) env('PAYLETTER_URL', ''), '/'),
        'clients' => [
            ['client_id' => env('PAYLETTER_CLIENT_ID'), 'search_key' => env('PAYLETTER_SEARCH_KEY'), 'kind' => 'online'],
            ['client_id' => env('PAYLETTER_CLIENT_ID_2'), 'search_key' => env('PAYLETTER_SEARCH_KEY_2'), 'kind' => 'online'],
            ['client_id' => env('PAYLETTER_CLIENT_ID_3'), 'search_key' => env('PAYLETTER_SEARCH_KEY_3'), 'kind' => 'terminal', 'store_code' => env('PAYLETTER_TERMINAL_STORE')],
        ],
    ],
    // 카드결제 기준 정산: 이용료(%) · 이용료에 붙는 부가세(%) — 원본 SP_CARD_RATE / SP_CARD_VAT
    'card_settle_rate' => 8.5,
    'card_settle_vat' => 10,

    // 인증한 휴대폰 번호를 이 세션에서 몇 분 동안 유지할지
    'phone_session_minutes' => 60,
];

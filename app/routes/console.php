<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 미결제 주문 만료 → 캐파·재고 반환 (매분 실행: php artisan schedule:work)
Artisan::command('orders:expire-pending', function (\App\Services\OrderService $orders) {
    $this->info('만료: '.$orders->expirePending().'건');
})->purpose('결제 안 된 사이렌오더를 취소하고 캐파·재고를 돌려준다');

\Illuminate\Support\Facades\Schedule::command('orders:expire-pending')->everyMinute();

// 업체별 정산주기에 따라 자동 정산 (오늘이 정산일인 업체만, 직전 정산 다음 날 ~ 어제)
Artisan::command('settlements:run-due', function (\App\Services\SettlementService $settlements) {
    $made = $settlements->runDue();
    $this->info("정산서 {$made->count()}건 생성");
})->purpose('정산주기가 도래한 업체의 정산서를 만든다');

\Illuminate\Support\Facades\Schedule::command('settlements:run-due')->dailyAt('06:00');

// 공연이 끝난 티켓에 관람 마일리지·스탬프 지급 (공연 시작 3시간 뒤부터)
Artisan::command('benefits:grant-attendance', function (\App\Services\Benefits\BenefitService $benefits) {
    $this->info('관람 혜택 지급: '.$benefits->grantAttendance().'매');
})->purpose('관람이 끝난 티켓에 마일리지와 관람 스탬프를 준다');

\Illuminate\Support\Facades\Schedule::command('benefits:grant-attendance')->hourly();

// 전국 공연장 DB: KOPIS 공연시설 목록 받기 (--details 면 시설마다 주소·객석·홀까지, 수천 건이라 오래 걸림)
Artisan::command('venues:import-kopis {--details : 시설마다 상세(주소·객석·홀)까지 받기}', function (\App\Services\KopisVenueImporter $kopis) {
    if (! $kopis->ready()) {
        $this->warn('KOPIS_API_KEY 가 없어요. kopis.or.kr 에서 서비스 키를 발급받아 서버 환경 변수에 넣어 주세요.');

        return 0;
    }
    try {
        $r = $kopis->importList(fn ($page, $n) => $this->line("  {$page}쪽 · {$n}곳"));
        $this->info("공연시설 새로 {$r['added']}곳 · 갱신 {$r['updated']}곳 · 기본 목록 정리 {$r['removed']}곳");
        if ($this->option('details')) {
            $todo = \App\Models\VenueCatalog::where('source', 'kopis')->whereNull('address')->get();
            $bar = $this->output->createProgressBar($todo->count());
            foreach ($todo as $row) {
                $kopis->fillDetail($row);
                $bar->advance();
                usleep(150_000);   // KOPIS 서버 부담 줄이기
            }
            $bar->finish();
            $this->newLine();
        }
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    return 0;
})->purpose('KOPIS 공연시설 목록으로 전국 공연장 DB 를 채운다');

\Illuminate\Support\Facades\Schedule::command('venues:import-kopis')->monthlyOn(1, '04:00');

// 다담다 이관: 원본 관리자 화면에서 읽은 상품 JSON → 한 판매자 상품만 새 매장으로 (다시 돌려도 같은 상품을 고친다)
Artisan::command('dadamda:import-products
    {file=database/import/dadamda/arena1_products.json : 원본 상품 JSON}
    {--seller=arena1 : 이 원본 판매자 아이디의 상품만}
    {--store= : 넣을 매장 코드 (없으면 원본 브랜드 이름으로 새 업체·매장을 만든다, 기본 = 판매자 아이디)}
    {--images : 원본 사진도 받아 저장}', function (\App\Services\DadamdaProductImporter $importer) {
    $path = $this->argument('file');
    $path = is_file($path) ? $path : base_path($path);
    $items = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (! is_array($items)) {
        $this->error("JSON 파일을 읽지 못했어요: {$this->argument('file')}");

        return 1;
    }
    $seller = (string) $this->option('seller');
    $items = array_values(array_filter($items, fn ($p) => ($p['seller'] ?? null) === $seller));
    if (! $items) {
        $this->warn("판매자 {$seller} 의 상품이 파일에 없어요.");

        return 1;
    }

    $code = (string) ($this->option('store') ?: $seller);
    $store = \App\Models\Store::where('code', $code)->first();
    if (! $store) {
        // 가장 많이 쓴 브랜드 이름으로 업체·매장을 만든다 (주문은 운영사가 매장을 열어야 받는다)
        $brand = collect($items)->countBy('brand')->sortDesc()->keys()->first() ?: $seller;
        $store = \Illuminate\Support\Facades\DB::transaction(function () use ($brand, $code) {
            $vendor = \App\Models\Vendor::create(['name' => $brand, 'state' => 'approved']);

            return \App\Models\Store::create(['vendor_id' => $vendor->id, 'code' => $code, 'name' => $brand, 'is_open' => false]);
        });
        $this->info("새 매장을 만들었어요: {$store->name} ({$code}) — 운영사 화면에서 매장 정보를 채우고 열어 주세요.");
    }

    $r = $importer->import($items, $store, (bool) $this->option('images'));
    $this->info("{$store->name}: 새로 {$r['created']}개 · 갱신 {$r['updated']}개 · 사진 {$r['images']}장");
    foreach ($r['errors'] as $e) {
        $this->warn('  '.$e);
    }

    return 0;
})->purpose('원본 다담다 상품을 판매자 하나씩 새 매장으로 가져온다');

// 다담다 이관: 판매(주문) 기록 — 상품 이관 다음에. 구매자 정보 없이, 새 자동 정산에는 넣지 않는다
Artisan::command('dadamda:import-orders
    {file=database/import/dadamda/arena1_orders.json : 원본 주문 JSON}
    {--store=arena1 : 넣을 매장 코드 (상품을 넣은 매장)}', function (\App\Services\DadamdaOrderImporter $importer) {
    $path = $this->argument('file');
    $path = is_file($path) ? $path : base_path($path);
    $orders = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (! is_array($orders)) {
        $this->error("JSON 파일을 읽지 못했어요: {$this->argument('file')}");

        return 1;
    }
    $store = \App\Models\Store::where('code', (string) $this->option('store'))->first();
    if (! $store) {
        $this->error("매장 {$this->option('store')} 이(가) 없어요. 먼저 dadamda:import-products 로 상품을 넣어 주세요.");

        return 1;
    }

    $r = $importer->import($orders, $store);
    $this->info("{$store->name}: 주문 {$r['created']}건 · ".number_format($r['total']).'원 가져옴'
        ." · 이미 있음 {$r['skipped_existing']}건 · 입금대기(미결제) 제외 {$r['skipped_unpaid']}건");
    if ($r['status_updated']) {
        $this->line("  원본에서 상태가 바뀐 주문 {$r['status_updated']}건 갱신 (예: 수령완료 → 정산완료)");
    }
    foreach ($r['placeholders'] as $p) {
        $this->line("  원본에서 지워진 상품 → 숨김 상품으로 만듦: {$p}");
    }
    if ($r['cancel_requests']) {
        $this->warn('  원본 구매취소요청 → 판매취소로 넣음 (원본에서 확인 필요): '.implode(', ', $r['cancel_requests']));
    }
    foreach ($r['errors'] as $e) {
        $this->warn('  '.$e);
    }

    return 0;
})->purpose('원본 다담다 판매 기록을 새 매장 주문으로 가져온다');

// 다담다 이관: 정산 기록 — 판매 이관 다음에. 원본 금액과 1원이라도 다르면 넣지 않는다
Artisan::command('dadamda:import-settlements
    {file=database/import/dadamda/arena1_settlements.json : 원본 정산 JSON}
    {--store=arena1 : 상품·판매를 넣은 매장 코드}', function (\App\Services\DadamdaSettlementImporter $importer) {
    $path = $this->argument('file');
    $path = is_file($path) ? $path : base_path($path);
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (! is_array($data)) {
        $this->error("JSON 파일을 읽지 못했어요: {$this->argument('file')}");

        return 1;
    }
    $store = \App\Models\Store::where('code', (string) $this->option('store'))->first();
    if (! $store) {
        $this->error("매장 {$this->option('store')} 이(가) 없어요. 상품·판매를 먼저 가져와 주세요.");

        return 1;
    }

    $r = $importer->import($data, $store);
    $this->info("{$store->name}: 정산서 {$r['created']}장 · 묶은 주문 {$r['linked_orders']}건 · 이미 있음 {$r['skipped_existing']}장");
    if ($r['vendor_filled']) {
        $this->line('  업체 사업자 정보 채움: '.implode(', ', $r['vendor_filled']).' (계좌는 운영사 화면에서 입력)');
    }
    if ($p = $r['pending']) {
        $same = $p['expected'] === $p['actual'] ? '일치' : '불일치';
        $this->line('  원본 정산 대기 '.number_format($p['expected']).'원 ↔ 옮긴 수령완료 '.number_format($p['actual'])."원 ({$p['orders']}건) — {$same}. 이 주문들은 새 자동 정산에 들어가지 않아요.");
    }
    foreach ($r['errors'] as $e) {
        $this->warn('  '.$e);
    }

    return $r['errors'] ? 1 : 0;
})->purpose('원본 다담다 정산 기록을 새 정산서로 가져온다');

// 다담다 이관: 생산(입고) 기록 — 상품 이관 다음에. 이력만 넣고 재고·EIS 는 건드리지 않는다
Artisan::command('dadamda:import-production
    {file=database/import/dadamda/arena1_production.json : 원본 생산 기록 JSON}
    {--store=arena1 : 상품을 넣은 매장 코드}', function (\App\Services\DadamdaProductionImporter $importer) {
    $path = $this->argument('file');
    $path = is_file($path) ? $path : base_path($path);
    $rows = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (! is_array($rows)) {
        $this->error("JSON 파일을 읽지 못했어요: {$this->argument('file')}");

        return 1;
    }
    $store = \App\Models\Store::where('code', (string) $this->option('store'))->first();
    if (! $store) {
        $this->error("매장 {$this->option('store')} 이(가) 없어요. 먼저 dadamda:import-products 로 상품을 넣어 주세요.");

        return 1;
    }

    $r = $importer->import($rows, $store);
    $this->info("{$store->name}: 생산 기록 {$r['created']}건 · 합계 {$r['qty']}개 · 이미 있음 {$r['skipped_existing']}건 (재고는 바꾸지 않음)");
    foreach ($r['errors'] as $e) {
        $this->warn('  '.$e);
    }

    return $r['errors'] ? 1 : 0;
})->purpose('원본 다담다 생산 기록을 이력으로 가져온다');

// 혜택 원장: 해시 체인 검증 + 머클 루트 앵커 (체인이 정해지면 그 체인에 기록)
Artisan::command('ledger:anchor', function (\App\Services\Benefits\BenefitLedgerService $ledger) {
    $check = $ledger->verify();
    if (! $check['ok']) {
        $this->error("원장 위변조 의심: #{$check['broken_at']}번 기록부터 체인이 끊겼어요. 앵커를 만들지 않아요.");
        report(new RuntimeException("benefit_ledger chain broken at {$check['broken_at']}"));

        return 1;
    }
    $anchor = $ledger->anchor();
    $this->info($anchor ? "앵커 #{$anchor->id}: {$anchor->row_count}건 · {$anchor->merkle_root}" : '새 기록 없음');
})->purpose('혜택 원장을 검증하고 머클 루트로 묶는다');

\Illuminate\Support\Facades\Schedule::command('ledger:anchor')->dailyAt('03:00');

// ── NFT 티켓 · 카이아 ──
// 운영사 키 만들기 (storage/app/.kaia_operator_key, 권한 600). 화면에는 주소만 — 개인키는 출력하지 않는다.
Artisan::command('nft:operator', function () {
    $file = config('siren.nft.kaia.operator_key_file');
    $signer = app(\App\Services\Nft\Evm\EvmSigner::class);
    if (! is_file($file)) {
        $key = $signer->newKey();
        file_put_contents($file, $key['private']);
        @chmod($file, 0600);
        $this->info('운영사 키를 새로 만들었어요.');
    }
    $this->line('운영사 주소: '.$signer->address(trim(file_get_contents($file))));
    $this->line('테스트넷이면 이 주소로 Kairos 수도꼭지(faucet)에서 테스트 KAIA를 받아 주세요.');
})->purpose('카이아 운영사 키를 만들고 주소를 보여 준다');

Artisan::command('nft:status', function () {
    $kaia = app(\App\Services\Nft\KaiaTicketChain::class);
    $this->line('체인 설정: '.config('siren.nft.chain'));
    $this->line('RPC: '.config('siren.nft.kaia.rpc').' · 체인 ID '.$kaia->chainId());
    $addr = $kaia->operatorAddress();
    $wei = \App\Services\Nft\Evm\Hex::strip($kaia->balance($addr));
    $this->line("운영사 {$addr} · 잔액 ".rtrim(rtrim(number_format(hexdec($wei) / 1e18, 6, '.', ''), '0'), '.').' KAIA');
    $this->line('컨트랙트: '.($kaia->contract() ?: '(아직 없음 — nft:deploy)'));
    $this->line('대기·오류 토큰: '.\App\Models\TicketToken::where('status', 'pending')->orWhereNotNull('last_error')->count().'건');
})->purpose('카이아 연결·운영사 잔액·컨트랙트 상태');

// SirenTicket 컨트랙트 배포 → 주소를 설정(settings)에 저장
Artisan::command('nft:deploy {--base-uri=}', function () {
    $kaia = app(\App\Services\Nft\KaiaTicketChain::class);
    $artifact = json_decode(file_get_contents(base_path('blockchain/build/SirenTicket.json')), true);
    $base = $this->option('base-uri') ?: rtrim(config('app.url'), '/').'/nft/tickets/';
    $tx = $kaia->deploy($artifact['bytecode'], $base);
    $this->line("배포 트랜잭션: {$tx}");
    for ($i = 0; $i < 30; $i++) {
        sleep(2);
        $r = $kaia->receipt($tx);
        if ($r) {
            if (($r['status'] ?? '0x0') !== '0x1') {
                $this->error('배포 실패 (status '.$r['status'].')');

                return 1;
            }
            \App\Models\Setting::put(['kaia_contract_'.$kaia->network() => $r['contractAddress']]);
            $this->info('컨트랙트 주소: '.$r['contractAddress']);
            $this->line(config('siren.nft.kaia.explorer').'/address/'.$r['contractAddress']);

            return 0;
        }
    }
    $this->warn('아직 블록에 안 들어갔어요. 잠시 뒤 영수증을 확인해 주세요.');
})->purpose('카이아에 SirenTicket(양도 불가 NFT) 컨트랙트를 배포한다');

// 체인 전송 실패분 재시도 (발행·소각) + 입장 ‘사용됨’ 기록 한 줄로 보내기 — 공연 날 검표가 몰려도 게이트는 기다리지 않는다
Artisan::command('nft:retry', function (\App\Services\Nft\NftTicketService $nft) {
    $d = $nft->retryPending();
    $this->info("재전송 — 발행 {$d['mint']} · 소각 {$d['burn']} · 입장 {$d['used']}");
})->purpose('체인에 못 보낸 NFT 발행·소각·입장 기록을 다시 보낸다');

\Illuminate\Support\Facades\Schedule::command('nft:retry')->everyMinute()->withoutOverlapping();

// 보낸 거래가 체인에 실제로 반영됐는지 다시 읽어 확인 — 안 됐으면 nft:retry 가 다시 보내게 되돌린다
Artisan::command('nft:verify', function (\App\Services\Nft\NftTicketService $nft) {
    $d = $nft->verifyChain();
    $this->info("체인 확인 — 반영됨 {$d['ok']} · 다시 보냄 {$d['redo']} · 읽기 실패 {$d['error']}");
})->purpose('NFT 발행·소각·입장 거래가 체인에 반영됐는지 확인한다');

\Illuminate\Support\Facades\Schedule::command('nft:verify')->everyFiveMinutes()->withoutOverlapping();

// 검표원 계정 (공연장 입구 휴대폰 검표 화면만 쓰는 계정) — 관리 화면 ‘검표원’에서도 만든다
Artisan::command('staff:gate {email} {--name=검표원} {--gate= : 기본 게이트 이름 (예: 1번 게이트)}', function () {
    $email = strtolower(trim((string) $this->argument('email')));
    $user = \App\Models\User::firstOrNew(['email' => $email]);
    if ($user->exists && ! $user->isGate()) {
        $this->error('이미 다른 역할로 쓰는 이메일이에요.');

        return 1;
    }
    $user->fill(['name' => $this->option('name'), 'role' => 'gate', 'vendor_id' => null, 'gate_name' => $this->option('gate')]);
    if (! $user->exists) {
        $user->password = \Illuminate\Support\Str::random(40);
    }
    $user->save();
    $token = \Illuminate\Support\Facades\Password::broker('users')->createToken($user);
    $this->info("검표원 계정: {$email}".($user->gate_name ? " · {$user->gate_name}" : ''));
    $this->line('비밀번호 설정 링크: '.route('staff.password.reset', ['token' => $token, 'email' => $email]));
})->purpose('검표원 계정을 만들고 비밀번호 설정 링크를 출력한다');

// 상품명 번역 (원본 다담다: Claude API) — 새 상품·이름 바뀐 상품을 언어마다 최대 150개씩
Artisan::command('translations:products {--lang=*}', function (\App\Services\Translation\ProductTranslationService $tr) {
    if (! $tr->ready()) {
        $this->warn('ANTHROPIC_API_KEY 가 없어 건너뜀 — 상품명은 구글 번역이 맡아요.');

        return;
    }
    foreach ($this->option('lang') ?: array_keys(\App\Services\Translation\ProductTranslationService::LANGS) as $lang) {
        $r = $tr->run($lang);
        $this->info("{$lang}: {$r['translated']}개 번역".($r['errors'] ? ' · 실패 '.implode(' / ', $r['errors']) : ''));
    }
})->purpose('번역 대기 상품명을 Claude 로 번역해 사전에 넣는다');

\Illuminate\Support\Facades\Schedule::command('translations:products')->hourly()->withoutOverlapping();

// 새 서버에서 관리 계정 만들기: 비밀번호는 출력된 링크로 본인이 직접 정한다 (명령에 비밀번호를 넣지 않는다)
Artisan::command('staff:invite
    {email : 로그인 이메일}
    {--name=관리자 : 표시 이름}
    {--vendor= : 판매자 계정이면 업체 번호 (없으면 운영사 슈퍼관리자)}', function () {
    $email = strtolower(trim((string) $this->argument('email')));
    $vendorId = $this->option('vendor') ? (int) $this->option('vendor') : null;
    if ($vendorId && ! \App\Models\Vendor::whereKey($vendorId)->exists()) {
        $this->error("업체 {$vendorId}번이 없어요.");

        return 1;
    }
    $user = \App\Models\User::firstOrNew(['email' => $email]);
    if (! $user->exists) {
        $user->fill(['name' => $this->option('name'), 'role' => $vendorId ? 'vendor' : 'super_admin', 'vendor_id' => $vendorId]);
        $user->password = \Illuminate\Support\Str::random(40);   // 아무도 모르는 값 — 링크로 새로 정한다
        $user->save();
        $this->info('계정을 만들었어요: '.$email.' ('.($vendorId ? "판매자 · 업체 {$vendorId}" : '슈퍼관리자').')');
    } else {
        $this->line('이미 있는 계정이에요 — 비밀번호 설정 링크만 새로 만들어요.');
    }
    $token = \Illuminate\Support\Facades\Password::broker('users')->createToken($user);
    $this->line('비밀번호 설정 링크 (한 번만 쓰고, 일정 시간이 지나면 만료):');
    $this->line(route('staff.password.reset', ['token' => $token, 'email' => $email]));
})->purpose('관리 계정을 만들고 비밀번호 설정 링크를 출력한다');

// 샘플 작품(공연) 넣기 — 폴더의 manifest.json + 포스터·배너 이미지. 아티스트 사진은 git 에 넣지 않고 서버에만 둔다
Artisan::command('tickets:samples
    {dir : manifest.json 과 이미지가 있는 폴더}
    {--fresh : 이미 넣은 샘플(slug sample-*)을 지우고 다시}', function (\App\Services\VenueSetup $venueSetup) {
    $dir = rtrim((string) $this->argument('dir'), '/'.DIRECTORY_SEPARATOR);
    $items = json_decode((string) @file_get_contents($dir.'/manifest.json'), true);
    if (! is_array($items)) {
        $this->error("manifest.json 을 읽지 못했어요: {$dir}");

        return 1;
    }
    if ($this->option('fresh')) {
        foreach (\App\Models\Production::where('slug', 'like', 'sample-%')->get() as $old) {
            foreach ($old->events()->get() as $e) {
                if ($e->tickets()->exists()) {
                    $this->warn("{$old->title}: 팔린 티켓이 있어 지우지 않아요.");

                    continue 2;
                }
                $e->delete();
            }
            $old->delete();
        }
    }
    $put = function (?string $file) use ($dir): ?string {
        if (! $file || ! is_file($dir.'/'.$file)) {
            return null;
        }
        $path = 'productions/'.\Illuminate\Support\Str::random(40).'.'.pathinfo($file, PATHINFO_EXTENSION);
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, file_get_contents($dir.'/'.$file));

        return $path;
    };

    $made = 0;
    foreach ($items as $it) {
        $slug = 'sample-'.$it['key'];
        if (\App\Models\Production::where('slug', $slug)->exists()) {
            $this->line("이미 있음: {$it['title']}");

            continue;
        }
        $venue = \App\Models\Venue::firstOrCreate(['name' => $it['venue']]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($it, $slug, $venue, $put, $venueSetup) {
            $p = \App\Models\Production::create([
                'slug' => $slug, 'title' => $it['title'], 'artist' => $it['artist'] ?? '', 'genre' => $it['genre'] ?? 'concert',
                'venue' => $venue->name, 'venue_id' => $venue->id, 'theme_color' => $it['theme_color'] ?? '#6C4BFF',
                'poster_path' => $put($it['poster'] ?? null), 'banner_path' => $put($it['banner'] ?? null),
                'runtime_minutes' => $it['runtime'] ?? null, 'age_rating' => $it['age'] ?? null, 'description' => $it['description'] ?? null,
                'badge' => $it['badge'] ?? null, 'is_featured' => (bool) ($it['featured'] ?? false), 'sort' => (int) ($it['sort'] ?? 0),
            ]);
            $tiers = collect($it['tiers'] ?? ['VIP' => [150000, 120], 'R' => [121000, 200], 'S' => [99000, 260]])
                ->map(fn ($t) => ['price' => (int) $t[0], 'capacity' => (int) $t[1]])->all();
            foreach ($it['dates'] as $n => $at) {
                $starts = \Illuminate\Support\Carbon::parse($at);
                $event = \App\Models\Event::create([
                    'production_id' => $p->id, 'slug' => $slug.'-'.($n + 1),
                    'name' => $it['title'].(count($it['dates']) > 1 ? ' · DAY '.($n + 1) : ''), 'artist' => $it['artist'] ?? '',
                    'venue' => $venue->name, 'venue_id' => $venue->id, 'starts_at' => $starts, 'doors_at' => $starts->copy()->subHour(),
                    'sales_open_at' => isset($it['sales_open']) ? \Illuminate\Support\Carbon::parse($it['sales_open']) : now()->subDay(),
                    'theme_color' => $p->theme_color, 'max_per_buyer' => 4, 'status' => 'scheduled',
                ]);
                $venueSetup->createSections($event, $tiers, -1);   // 구역 모양대로 좌석 — 좌석도 위에서 직접 고른다
                $venueSetup->ensureSlots($event);
            }
        });
        $made++;
        $this->info("샘플 작품: {$it['title']} (회차 ".count($it['dates']).'개)');
    }
    $this->info("새로 넣은 샘플 작품 {$made}개");
})->purpose('샘플 작품·회차·좌석을 manifest.json 으로 넣는다 (개발 서버용)');

// 샘플 공연장 도면 (엔드 무대 아레나: 메인 무대·돌출 무대·콘솔, 플로어 F1~F4, 스탠드 2xx·3xx) — 편집기로 다듬을 수 있다
Artisan::command('tickets:demo-plan
    {venue : 공연장 이름}
    {--apply= : 이 작품(slug)의 회차 좌석을 도면으로 바꾼다 (팔린 티켓이 없을 때만)}', function (\App\Services\SeatMap\SeatPlanService $plans, \App\Services\SeatMap\SeatMapService $maps) {
    $venue = \App\Models\Venue::firstOrCreate(['name' => (string) $this->argument('venue')]);
    $map = $plans->create($venue, $venue->name.' · 엔드 무대 (샘플 도면)');
    $rect = fn ($code, $tier, $cx, $cy, $w, $h, $rot, $rows, $per, $alpha = false) => ['code' => $code, 'tier' => $tier, 'rows' => $rows, 'per' => $per,
        'shape' => ['type' => 'rect', 'x' => $cx - $w / 2, 'y' => $cy - $h / 2, 'w' => $w, 'h' => $h, 'rot' => $rot, 'curve' => 0,
            'row1' => 'top', 'dir' => 'ltr', 'align' => 'center', 'rowLabels' => $alpha ? 'alpha' : 'num']];
    $sections = [
        $rect('F1', 'VIP', 375, 185, 150, 50, 0, 6, 20), $rect('F2', 'VIP', 625, 185, 150, 50, 0, 6, 20),
        $rect('F3', 'VIP', 380, 360, 160, 120, 0, 14, 22), $rect('F4', 'VIP', 620, 360, 160, 120, 0, 14, 22),
    ];
    foreach (['202' => 230, '203' => 350, '204' => 470, '205' => 590] as $code => $cy) {
        $sections[] = $rect($code, 'R', 805, $cy, 110, 64, -90, 8, 18, true);   // 오른쪽 스탠드: 무대·플로어(왼쪽)를 본다
    }
    foreach (['214' => 230, '213' => 350, '212' => 470, '211' => 590] as $code => $cy) {
        $sections[] = $rect($code, 'R', 195, $cy, 110, 64, 90, 8, 18, true);    // 왼쪽 스탠드
    }
    $sections[] = $rect('206', 'R', 735, 690, 120, 64, -45, 8, 20);
    foreach (['207' => 620, '208' => 500, '209' => 380] as $code => $cx) {
        $sections[] = $rect($code, 'R', $cx, 735, 112, 64, 0, 8, 20);
    }
    $sections[] = $rect('210', 'R', 265, 690, 120, 64, 45, 8, 20);
    foreach (['314' => 230, '313' => 350, '312' => 470, '311' => 590] as $code => $cy) {
        $sections[] = $rect($code, 'S', 95, $cy, 110, 70, 90, 10, 18, true);    // 왼쪽 2층
    }
    $sections[] = $rect('310', 'S', 195, 790, 130, 70, 45, 10, 20);
    $sections[] = $rect('309', 'S', 400, 850, 170, 70, 0, 10, 28);
    $sections[] = $rect('308', 'S', 600, 850, 170, 70, 0, 10, 28);

    $plans->save($map, [
        'tiers' => [['key' => 'VIP', 'name' => 'VIP', 'color' => '#8B5CF6', 'price' => 198000], ['key' => 'R', 'name' => 'R', 'color' => '#3B82F6', 'price' => 176000],
            ['key' => 'S', 'name' => 'S', 'color' => '#10B981', 'price' => 143000]],
        'plan' => [
            'stage' => ['x' => 300, 'y' => 30, 'w' => 400, 'h' => 80, 'rot' => 0, 'label' => 'STAGE'],
            'objects' => [['x' => 478, 'y' => 110, 'w' => 44, 'h' => 120, 'rot' => 0, 'label' => ''], ['x' => 435, 'y' => 230, 'w' => 130, 'h' => 56, 'rot' => 0, 'label' => 'STAGE'],
                ['x' => 390, 'y' => 470, 'w' => 220, 'h' => 32, 'rot' => 0, 'label' => 'CONSOLE']],
            'labels' => [['x' => 500, 'y' => 640, 'text' => 'FLOOR', 'size' => 26], ['x' => 500, 'y' => 945, 'text' => '2F', 'size' => 30]],
        ],
        'sections' => $sections,
    ]);
    $map = $map->fresh('sections');
    $this->info("도면 #{$map->id}: 구역 {$map->sections->count()}개 · 좌석 ".number_format($map->totalSeats()).'석');

    if ($slug = $this->option('apply')) {
        $production = \App\Models\Production::where('slug', $slug)->firstOrFail();
        foreach ($production->events()->get() as $event) {
            if ($event->tickets()->exists()) {
                $this->warn("{$event->name}: 팔린 티켓이 있어 바꾸지 않아요.");

                continue;
            }
            \Illuminate\Support\Facades\DB::transaction(function () use ($event, $map, $maps) {
                $event->sections()->delete();
                $maps->applyToEvent($event, $map);
            });
            $this->info("{$event->name}: 도면 적용");
        }
        $production->update(['venue' => $venue->name, 'venue_id' => $venue->id]);
    }
})->purpose('샘플 공연장 도면(엔드 무대 아레나)을 만들고, 작품 회차에 적용한다');

// 정산 보고서: 결제 시각(evt_time)이 비어 있는 페이레터 줄을 다시 불러와 채운다 (2026-11-24 칸 추가 전에 저장된 줄).
//  이미 있는 줄은 중복 저장되지 않고 비어 있는 시각만 채워진다. 키는 .env 의 PAYLETTER_* (출력하지 않음).
//  취소 줄은 취소한 날 조회에 나올 수 있어 끝 날짜 + 10일까지 조회한다 (페이레터 반영 지연 LAG 와 같은 폭).
Artisan::command('settlement:pg-fill-time
    {--store= : 매장 코드 (그 매장의 업체)}
    {--dry : 조회할 날짜만 보여 주기}', function (\App\Services\PgSettlementService $pg) {
    $store = \App\Models\Store::where('code', (string) $this->option('store'))->first();
    if (! $store || ! $store->vendor) {
        $this->error('매장 코드를 --store= 로 주세요 (예: --store=arena1).');

        return 1;
    }
    $vendor = $store->vendor;
    $q = \Illuminate\Support\Facades\DB::table('settle_pg_rows')->where('vendor_id', $vendor->id)->where('evt_time', '');
    $empty = (clone $q)->count();
    if (! $empty) {
        $this->info("{$vendor->name}: 결제 시각이 비어 있는 줄이 없어요.");

        return 0;
    }
    $from = (string) (clone $q)->min('approved_on');
    $to = min(\Illuminate\Support\Carbon::parse((string) (clone $q)->max('approved_on'))->addDays(10)->toDateString(), now()->subDay()->toDateString());
    $this->line("{$vendor->name}: 시각 없는 줄 {$empty}줄 · 조회 {$from} ~ {$to}");
    if ($this->option('dry')) {
        return 0;
    }
    if (! $pg->clients()) {
        $this->error('페이레터 조회 키 설정이 없어요 (.env 의 PAYLETTER_*).');

        return 1;
    }
    $loadId = null;
    $errs = 0;
    for ($d = \Illuminate\Support\Carbon::parse(substr($from, 0, 10)); $d->toDateString() <= $to; $d->addDay()) {
        $r = $pg->loadDay($vendor, $d->toDateString(), $loadId, "결제 시각 보충 {$from} ~ {$to}");
        if (! $r['ok'] || $r['errors']) {
            $errs++;
            $this->warn('  '.$d->toDateString().' '.($r['msg'] ?? implode(' / ', $r['errors'])));
        }
        $loadId = $r['load_id'] ?? $loadId;
    }
    $left = (clone $q)->count();
    $this->info("채움 ".($empty - $left)."줄 · 아직 빈 줄 {$left}줄 · 실패한 날 {$errs}일");

    return 0;
})->purpose('정산 보고서용 페이레터 결제 시각(evt_time)이 빈 줄을 다시 불러와 채운다');

// 슈퍼관리자 OTP 끄기 — 휴대폰을 잃어버렸거나 잠겼을 때 (원본 다담다: UPDATE happy_admin_otp SET enabled='N' …)
Artisan::command('admin:otp-off {email}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->first();
    if (! $user || ! $user->isSuperAdmin()) {
        $this->error('운영사 계정을 찾지 못했어요.');

        return 1;
    }
    \App\Services\Auth\AdminOtp::disable($user);
    $this->info("{$email} 의 OTP 를 껐어요. 비밀번호만으로 로그인한 뒤 다시 등록하세요.");

    return 0;
})->purpose('슈퍼관리자 OTP 끄기 (휴대폰 분실·잠김 복구)');

// 유상 포인트: 유효기간이 지난 묶음 소멸 → 일일 대사(잔액 = 묶음 잔량 합 = 원장 합, 해시 체인)와 한도 집계
Artisan::command('points:expire', function (\App\Services\Points\PointLedger $ledger) {
    $this->info('소멸시킨 포인트 묶음: '.$ledger->expireDue());
})->purpose('유효기간이 지난 유상 포인트를 소멸시킨다');

Artisan::command('points:reconcile {--date=}', function (\App\Services\Points\PointReconciler $reconciler) {
    // 새벽에 돌므로 기본은 어제 하루를 마감한다 (계정 검증과 발행잔액은 지금 시점)
    $stat = $reconciler->run($this->option('date') ? \Illuminate\Support\Carbon::parse($this->option('date')) : now()->subDay());
    $this->info("{$stat->date->toDateString()} — 발행잔액 ".number_format($stat->outstanding).'원 · 올해 발행 '.number_format($stat->issued_year)."원 · 계정 {$stat->accounts} · 불일치 {$stat->mismatches}");

    return $stat->mismatches > 0 ? 1 : 0;
})->purpose('유상 포인트 일일 대사와 등록 면제 한도 집계 (어긋난 계정은 동결)');

\Illuminate\Support\Facades\Schedule::command('points:expire')->dailyAt('04:00')->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('points:reconcile')->dailyAt('04:20')->withoutOverlapping();

// 유상 포인트 원장 앵커: 원장 줄을 묶어 해시를 만들고(--seal), 체인에 순서대로 적고, 적힌 것을 확인한다
Artisan::command('points:anchor {--seal : 아직 묶이지 않은 원장 줄을 새 묶음으로 만든다}', function (\App\Services\Points\PointAnchorService $anchor) {
    if ($this->option('seal')) {
        $this->info('새 묶음: '.$anchor->seal());
    }
    $d = $anchor->push();
    $this->info("체인 — 확정 {$d['confirmed']} · 보냄 {$d['sent']} · 대기 {$d['waiting']}");
    if ($d['error']) {
        $this->error($d['error']);

        return 1;
    }

    return 0;
})->purpose('유상 포인트 원장 묶음을 체인에 적는다');

Artisan::command('points:anchor-verify {--chain : 확정된 묶음은 체인도 다시 읽어 대조한다}', function (\App\Services\Points\PointAnchorService $anchor) {
    $issues = $anchor->verify((bool) $this->option('chain'));
    foreach ($issues as $i) {
        $this->error($i);
    }
    $this->info('묶음 '.\App\Models\PointAnchorBatch::count().'개 · 어긋남 '.count($issues).'건');
    if ($issues) {
        \Illuminate\Support\Facades\Log::critical('[포인트 앵커] 원장이 묶음과 맞지 않습니다', ['issues' => array_slice($issues, 0, 20)]);
    }

    return $issues ? 1 : 0;
})->purpose('DB 원장을 다시 계산해 묶음(과 체인)과 대조한다');

Artisan::command('points:anchor-deploy', function () {
    $kaia = app(\App\Services\Nft\KaiaTicketChain::class);
    $key = 'kaia_point_anchor_'.$kaia->network();
    if ($old = \App\Models\Setting::query()->whereKey($key)->value('value')) {
        $this->error("이미 배포한 주소가 있어요: {$old} — 새로 배포하면 지난 기록과 끊깁니다. 정말 필요하면 설정에서 그 값을 먼저 지우세요.");

        return 1;
    }
    $artifact = json_decode(file_get_contents(base_path('blockchain/build/SirenAnchor.json')), true);
    $tx = $kaia->deployBytecode($artifact['bytecode']);
    $this->line("배포 트랜잭션: {$tx}");
    for ($i = 0; $i < 30; $i++) {
        sleep(2);
        if ($r = $kaia->receipt($tx)) {
            if (($r['status'] ?? '0x0') !== '0x1') {
                $this->error('배포 실패 (status '.$r['status'].')');

                return 1;
            }
            \App\Models\Setting::put([$key => $r['contractAddress']]);
            $this->info('앵커 컨트랙트 주소: '.$r['contractAddress']);
            $this->line(config('siren.nft.kaia.explorer').'/address/'.$r['contractAddress']);

            return 0;
        }
    }
    $this->warn('아직 블록에 안 들어갔어요. 잠시 뒤 영수증을 확인해 주세요.');

    return 1;
})->purpose('카이아에 SirenAnchor(포인트 원장 앵커) 컨트랙트를 배포한다');

\Illuminate\Support\Facades\Schedule::command('points:anchor --seal')->dailyAt('04:40')->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('points:anchor')->everyTenMinutes()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('points:anchor-verify --chain')->dailyAt('05:00')->withoutOverlapping();

// cron 을 걸 수 없는 호스팅용: 마지막으로 돈 뒤 때가 지난 예약 작업을 한 번씩 돌린다 (SIREN_WEB_CRON=true 면 방문 때 자동으로 불린다)
Artisan::command('schedule:catch-up', function (\App\Services\ScheduleCatchUp $catchUp) {
    $ran = $catchUp->run();
    $this->info('돌린 예약 작업 '.count($ran).'개'.($ran ? ': '.implode(', ', $ran) : ''));
})->purpose('놓친 예약 작업을 따라잡아 돌린다 (cron 없는 호스팅)');

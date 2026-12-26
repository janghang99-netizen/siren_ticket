<?php

namespace App\Http\Middleware;

use App\Services\ScheduleCatchUp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 예약 작업(cron)을 걸 수 없는 호스팅용: 방문이 있을 때, 응답을 보낸 뒤에, 많아야 1분에 한 번 밀린 예약 작업을 돌린다.
 * SIREN_WEB_CRON=true 인 서버에서만 켠다. 진짜 cron 이 있는 서버(로컬 도커의 scheduler)는 켜지 않는다.
 */
class WebCron
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('siren.web_cron') || ! Cache::add('siren:schedule:web-tick', 1, 60)) {
            return;
        }
        try {
            ignore_user_abort(true);
            @set_time_limit(600);
            app(ScheduleCatchUp::class)->run();
        } catch (Throwable $e) {
            report($e);
        }
    }
}

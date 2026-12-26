<?php

namespace App\Services;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 예약 작업(cron)을 걸 수 없는 호스팅용 — 마지막으로 돈 뒤 지금까지 "때가 지난" 예약 작업을 한 번씩 돌린다.
 * schedule:run 은 딱 그 분(分)에 불려야만 일을 하지만, 이건 늦게 불려도 놓친 작업(새벽 대사 등)을 따라잡는다.
 * 작업은 이 프로세스 안에서 돌린다(별도 프로세스를 띄울 수 없는 호스팅이 있다).
 */
class ScheduleCatchUp
{
    private const LAST = 'siren:schedule:last-run';

    /** @return list<string> 돌린 작업 */
    public function run(): array
    {
        $lock = Cache::lock('siren:schedule:catch-up', 900);
        if (! $lock->get()) {
            return [];
        }
        try {
            $now = now();
            $last = Cache::get(self::LAST);
            // 처음이면 지난 1분만, 오래 쉬었으면 하루치만 본다 (작업마다 한 번씩만 돌므로 밀린 만큼 반복하지 않는다)
            $since = $last ? max((int) $last, $now->copy()->subDay()->timestamp) : $now->copy()->subMinute()->timestamp;
            Cache::forever(self::LAST, $now->timestamp);
            $ran = [];
            foreach (app(Schedule::class)->events() as $event) {
                $tz = $event->timezone ?: config('app.timezone');
                $prev = (new CronExpression($event->expression))->getPreviousRunDate($now->copy()->setTimezone($tz)->toDateTime(), 0, true);
                if ($prev->getTimestamp() <= $since) {
                    continue;
                }
                $name = $event instanceof CallbackEvent ? ($event->description ?: 'callback') : trim((string) preg_replace('/^.*?artisan[\'"]?\s+/', '', (string) $event->command));
                try {
                    $event instanceof CallbackEvent ? $event->run(app()) : Artisan::call($name);
                    $ran[] = $name;
                } catch (Throwable $e) {
                    Log::error('[예약 작업 따라잡기] 실패: '.$name, ['error' => $e->getMessage()]);
                }
            }

            return $ran;
        } finally {
            $lock->release();
        }
    }
}

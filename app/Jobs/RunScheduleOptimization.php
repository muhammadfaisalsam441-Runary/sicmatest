<?php

namespace App\Jobs;

use App\Models\Scheduling\OptimizationJob;
use App\Services\Scheduling\SchedulerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menjalankan generator PHP di antrean agar request web tetap singkat.
 */
class RunScheduleOptimization implements ShouldQueue
{
    use Queueable;

    /**
     * Penyusunan tidak diulang otomatis: hasil yang sama akan diperoleh dari masukan yang sama.
     */
    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public OptimizationJob $optimizationJob)
    {
        $this->timeout = $optimizationJob->time_limit_seconds + (int) config('sicma.scheduler.grace_seconds') + 30;
    }

    public function handle(SchedulerService $scheduler): void
    {
        $job = $this->optimizationJob->fresh();
        if (! $job) {
            return;
        }

        $scheduler->runNow($job);
    }

    public function failed(?Throwable $exception): void
    {
        $job = $this->optimizationJob->fresh();
        if (! $job) {
            return;
        }

        $detail = '';
        if ($exception !== null) {
            $cleaned = preg_replace('/\s+/', ' ', trim($exception->getMessage()));
            if (is_string($cleaned) && $cleaned !== '') {
                $detail = ' Detail: '.Str::limit($cleaned, 160);
            }
        }

        app(SchedulerService::class)->fail(
            $job,
            'Proses antrean generator PHP gagal atau melewati batas waktu. Periksa log queue lalu coba lagi.'.$detail,
        );
    }
}

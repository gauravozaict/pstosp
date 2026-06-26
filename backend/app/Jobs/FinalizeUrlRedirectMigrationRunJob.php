<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Services\Migration\MigrationRunReportWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FinalizeUrlRedirectMigrationRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    private int $runId;

    public function __construct(int $runId)
    {
        $this->runId = $runId;
    }

    public function handle(): void
    {
        $run = MigrationRun::query()->find($this->runId);
        if (!$run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        $remaining = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'url_redirect')
            ->whereIn('status', ['queued', 'running'])
            ->count();

        if ($remaining > 0) {
            FinalizeUrlRedirectMigrationRunJob::dispatch($run->id)
                ->delay(now()->addSeconds(5));
            return;
        }

        $counts = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'url_redirect')
            ->selectRaw("COUNT(*) as total")
            ->selectRaw("SUM(CASE WHEN status = 'succeeded' THEN 1 ELSE 0 END) as succeeded")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->first();

        $total = (int) ($counts->total ?? 0);
        $succeeded = (int) ($counts->succeeded ?? 0);
        $failed = (int) ($counts->failed ?? 0);

        $run->processed = $total;
        $run->succeeded = $succeeded;
        $run->failed = $failed;
        $run->status = 'finished';
        $run->finished_at = now();
        $run->save();

        app(MigrationRunReportWriter::class)->finalize($run->id, [
            'processed' => $total,
            'succeeded' => $succeeded,
            'failed' => $failed,
        ]);

        Log::info('URL redirect migration finished', [
            'run_id' => $run->id,
            'total' => $total,
            'succeeded' => $succeeded,
            'failed' => $failed,
        ]);
    }
}

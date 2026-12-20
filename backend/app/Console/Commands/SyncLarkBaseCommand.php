<?php

namespace App\Console\Commands;

use App\Jobs\PullLarkBaseJob;
use App\Jobs\PushLarkBaseJob;
use App\Models\LarkBaseTable;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncLarkBaseCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leadsy:lark-pull';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Trigger bidirectional pull and push synchronization for all active Lark Base tables';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tables = TenantContext::withoutTenantScope(
            fn () => LarkBaseTable::where('is_active', true)->get()
        );
        $pullCount = 0;
        $pushCount = 0;

        foreach ($tables as $table) {
            if ($table->allowsPull()) {
                Log::info("[Scheduler] Dispatching PullLarkBaseJob for table mapping ID: {$table->id}");
                PullLarkBaseJob::dispatch($table->id);
                $pullCount++;
            }
            if ($table->allowsPush()) {
                Log::info("[Scheduler] Dispatching PushLarkBaseJob for table mapping ID: {$table->id}");
                PushLarkBaseJob::dispatch($table->id);
                $pushCount++;
            }
        }

        $this->info("Successfully dispatched Lark Pull ({$pullCount}) and Push ({$pushCount}) jobs for active table mappings.");
        return Command::SUCCESS;
    }
}

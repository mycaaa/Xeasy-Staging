<?php

namespace App\Console\Commands;

use App\Services\ClaimScore\FinanceForensics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * SCHED-MEM-01 (19 Dec 2026): the Finance & Forensics board warm-up (SPEED-01) as its own command.
 * It ran inside the scheduler and needs about 160-180 MB per company; with the command-line limit of 128 MB it died
 * every hour since 17 Dec - and because it died inside the scheduler, the jobs due after it in the same minute
 * (punch queues, odometer auto-punch, BTC checks, queue worker) were skipped. Now: its own background process,
 * 512 MB, one company failing does not stop the other.
 */
class WarmFinanceForensics extends Command
{
    protected $signature = 'forensics:warm {--company=* : company ids (default 1 and 11)}';

    protected $description = 'Prepare the Finance & Forensics board in the background (VNR, VVNR)';

    public function handle(): int
    {
        @ini_set('memory_limit', '512M');
        $companies = array_map('intval', $this->option('company') ?: [1, 11]);
        foreach ($companies as $co) {
            $t = microtime(true);
            try {
                (new FinanceForensics($co))->warm();
                $this->line("company {$co}: ".round(microtime(true) - $t, 1).' s, peak '.round(memory_get_peak_usage(true) / 1048576).' MB');
            } catch (\Throwable $e) {
                Log::warning("Finance & Forensics warm-up company {$co}: ".$e->getMessage());
                $this->error("company {$co}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

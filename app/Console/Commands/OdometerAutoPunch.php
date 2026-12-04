<?php

namespace App\Console\Commands;

use App\Services\Odometer\OdoAutoPunch;
use Illuminate\Console\Command;

/** ODO-AUTO-01 (point 65): punch running-km entries uploaded in time with no odometer issue (VNR and VVNR). */
class OdometerAutoPunch extends Command
{
    protected $signature = 'odometer:auto-punch {--company=* : 1 = VNR, 11 = VVNR (default both)} {--limit=500}';

    protected $description = 'Punch in-time, clean running-km entries the way Verify (Running Km) does; hold late uploads for the Late Odometer screen';

    public function handle(): int
    {
        if (! OdoAutoPunch::ready()) {
            $this->info('auto-punch not ready (database update 0042 or settings)');

            return self::SUCCESS;
        }
        foreach (array_map('intval', $this->option('company') ?: [1, 11]) as $c) {
            try {
                // back-dated entries are flagged first, so the system never punches one that needs back-date approval
                try {
                    app(\App\Services\Odometer\BackdatedOdometerRule::class)->run($c);
                } catch (\Throwable $e) {
                    $this->warn("company {$c}: back-date flagging: ".$e->getMessage());
                }
                $conn = \App\Helpers\DatabaseSwitcher::getExpenseConnection($c);
                $yearId = (int) \App\Support\CurrentYear::id($conn);
                $r = OdoAutoPunch::run($conn, $yearId, null, (int) $this->option('limit'));
                $this->info(sprintf('company %d (%s) year %d: %d punched, %d left for Verify (Running Km), %d late held', $c, $conn, $yearId, $r['punched'], $r['left'], $r['late']));
            } catch (\Throwable $e) {
                $this->error("company {$c}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

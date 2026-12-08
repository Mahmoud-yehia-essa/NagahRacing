<?php

namespace App\Console\Commands;

use App\Services\StaleSessionCloserService;
use Illuminate\Console\Command;

class AutoCloseStaleTrainingSessions extends Command
{
    protected $signature = 'sessions:auto-close-stale';

    protected $description = 'Automatically close abandoned training sessions that stopped sending updates beyond the configured timeout.';

    public function handle(StaleSessionCloserService $closer): int
    {
        $closed = $closer->closeStaleSessions(true);
        $this->info("Auto-closed {$closed} stale training session(s).");
        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;

class PruneAuditLogs extends Command
{
    protected $signature = 'auditlogs:prune {--days=180}';

    protected $description = 'Delete audit log entries older than the retention window';

    public function handle(): int
    {
        $days = (int) $this->option('days');

        $deleted = AuditLog::where('created_at', '<', now()->subDays($days))->delete();

        $this->info("Pruned {$deleted} audit log entries older than {$days} days.");

        return self::SUCCESS;
    }
}

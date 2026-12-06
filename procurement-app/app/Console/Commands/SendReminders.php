<?php

namespace App\Console\Commands;

use App\Jobs\RunInWorkspace;
use App\Procurement\Notices;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily reminders for every organization using Procurement (ADR-0041
 * Phase 2): supplier documents expiring or expired. Each organization runs
 * on the queue inside its own tenant; repeats add nothing (dedupe keys).
 */
class SendReminders extends Command
{
    protected $signature = 'procurement:reminders';

    protected $description = 'Queue the daily reminders (supplier documents expiring or expired) for every organization';

    public function handle(): int
    {
        $organizations = DB::table('workspaces')->distinct()->pluck('organization_id');
        foreach ($organizations as $organizationId) {
            RunInWorkspace::dispatch((string) $organizationId, Notices::class, 'documentReminders', []);
        }
        $this->info("Reminders queued for {$organizations->count()} organizations.");

        return self::SUCCESS;
    }
}

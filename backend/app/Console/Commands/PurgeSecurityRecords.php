<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Deletes administrator sessions that ended more than a day ago. Scheduled daily. */
class PurgeSecurityRecords extends Command
{
    protected $signature = 'dso:security:purge';
    protected $description = 'Delete expired and revoked administrator sessions';

    public function handle(): int
    {
        $cutoff = now()->subDay();
        $deleted = DB::table('admin_sessions')
            ->where(fn ($q) => $q->where('expires_at', '<', $cutoff)->orWhere('revoked_at', '<', $cutoff)
                ->orWhere('last_seen_at', '<', $cutoff->copy()->subMinutes(config('dso.session.idle_minutes'))))
            ->delete();
        $this->info("Deleted $deleted old sessions.");

        return self::SUCCESS;
    }
}

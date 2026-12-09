<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the web application's MySQL user only the table rights it needs.
 * Audit and revision tables are append-only for it; roles and permissions are read-only; it cannot change the schema.
 * Run as the schema owner after each migration: php artisan dso:db:grant
 */
class GrantAppUser extends Command
{
    protected $signature = 'dso:db:grant {user? : MySQL user name (default: DB_USERNAME)} {--host=* : Host part(s) of the account (default: 127.0.0.1 and localhost)}';
    protected $description = 'Apply least-privilege table grants for the application database user';

    private const READ_WRITE = [
        'admin_users', 'admin_sessions', 'content_entries', 'media_assets', 'media_usage', 'site_settings',
        'people_instrument_groups', 'people_instruments', 'people_musicians', 'people_musician_instruments',
        'people_leadership_assignments', 'people_alumni', 'people_contributors', 'cache', 'cache_locks',
    ];
    private const APPEND_ONLY = ['audit_events', 'content_revisions', 'people_record_revisions'];
    private const READ_ONLY = ['roles', 'permissions', 'role_permissions', 'user_roles'];

    public function handle(): int
    {
        $user = (string) ($this->argument('user') ?: config('database.connections.mysql.username'));
        $hosts = $this->option('host') ?: ['127.0.0.1', 'localhost'];
        if (! preg_match('/^[A-Za-z0-9_]{1,32}$/', $user) || $user === config('database.connections.migrator.username')) {
            $this->error('Give the application user, not the schema owner.');

            return self::FAILURE;
        }
        $db = DB::connection('migrator');
        $schema = $db->getDatabaseName();
        foreach ($hosts as $host) {
            if (! preg_match('/^[A-Za-z0-9_.:%-]{1,255}$/', $host)) {
                $this->error("Invalid host: $host");

                return self::FAILURE;
            }
            $account = "'$user'@'$host'";
            // Start from nothing on this schema, then add table rights. A missing grant is not an error.
            $revoke = function (string $target) use ($db, $account) {
                try {
                    $db->unprepared("REVOKE ALL PRIVILEGES ON $target FROM $account");
                } catch (\Illuminate\Database\QueryException $error) {
                    if (! in_array($error->errorInfo[1] ?? null, [1141, 1147], true)) {
                        throw $error;
                    }
                }
            };
            try {
                $revoke("`$schema`.*");
            } catch (\Illuminate\Database\QueryException $error) {
                $this->warn("Skipping $account: ".($error->errorInfo[2] ?? 'cannot change its rights').'.');

                continue;
            }
            foreach ([...self::READ_WRITE, ...self::APPEND_ONLY, ...self::READ_ONLY] as $table) {
                $revoke("`$schema`.`$table`");
            }
            foreach (self::READ_WRITE as $table) {
                $db->unprepared("GRANT SELECT, INSERT, UPDATE, DELETE ON `$schema`.`$table` TO $account");
            }
            foreach (self::APPEND_ONLY as $table) {
                $db->unprepared("GRANT SELECT, INSERT ON `$schema`.`$table` TO $account");
            }
            foreach (self::READ_ONLY as $table) {
                $db->unprepared("GRANT SELECT ON `$schema`.`$table` TO $account");
            }
            $this->info("Granted least-privilege access to $account on $schema.");
        }

        return self::SUCCESS;
    }
}

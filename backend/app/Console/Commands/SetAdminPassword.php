<?php

namespace App\Console\Commands;

use App\Auth\AdminSessions;
use App\Auth\Passwords;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets a new password for an existing administrator (for example one imported with an old scrypt hash).
 * The password is typed at a hidden prompt, never passed on the command line. Existing sessions are ended.
 */
class SetAdminPassword extends Command
{
    protected $signature = 'dso:admin:password {email}';
    protected $description = 'Set a new password for an existing administrator account';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = DB::table('admin_users')->where('email', $email)->first();
        if (! $user) {
            $this->error('No administrator account uses that email address.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('New password (input hidden)');
        if ($error = Passwords::policyError($password, ['email' => $email])) {
            $this->error($error);

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('Repeat the new password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($user, $password) {
            DB::table('admin_users')->where('id', $user->id)->update([
                'password_hash' => Passwords::hash($password), 'password_changed_at' => now(),
                'failed_login_count' => 0, 'locked_until' => null, 'updated_at' => now(),
            ]);
            AdminSessions::revokeAllFor($user->id);
            Audit::record('admin.password_set_by_operator', 'admin_user', $user->id, [], null);
        });
        $this->info("Password updated for $email. Account status: {$user->status}.");

        return self::SUCCESS;
    }
}

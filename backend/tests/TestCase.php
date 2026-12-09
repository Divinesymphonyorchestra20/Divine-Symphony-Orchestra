<?php

namespace Tests;

use App\Auth\AdminSessions;
use App\Auth\Passwords;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    public const PASSWORD = 'Correct-Horse-Battery-42';

    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        // Tests rebuild the schema, so they connect to the separate dso_test database as the schema owner.
        $config = $app['config'];
        if ($config->get('database.connections.mysql.database') !== 'dso_test') {
            throw new \RuntimeException('Tests must run against the dso_test database.');
        }
        $config->set('database.connections.mysql.username', $config->get('database.connections.migrator.username'));
        $config->set('database.connections.mysql.password', $config->get('database.connections.migrator.password'));

        return $app;
    }

    /** Creates an active administrator with the given role and returns [id, email]. */
    protected function makeAdmin(string $role = 'owner', string $status = 'active', ?string $hash = null): array
    {
        $id = (string) Str::uuid();
        $email = $role.'-'.Str::lower(Str::random(6)).'@dso.test';
        DB::table('admin_users')->insert([
            'id' => $id, 'email' => $email, 'full_name' => ucfirst($role).' Tester',
            'password_hash' => $hash ?? Passwords::hash(self::PASSWORD), 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role_id' => DB::table('roles')->where('key', $role)->value('id'), 'assigned_at' => now()]);

        return [$id, $email];
    }

    /** Signs in as a new administrator and returns request headers carrying the session. */
    protected function actingAsAdmin(string $role = 'owner'): array
    {
        [$id] = $this->makeAdmin($role);

        return ['Authorization' => 'Bearer '.AdminSessions::create($id)];
    }
}

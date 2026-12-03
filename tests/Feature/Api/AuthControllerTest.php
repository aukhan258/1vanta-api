<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_valid_credentials_return_a_token_usable_on_protected_routes(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Member',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
            'role_id' => $roleId,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ]);

        $response->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.email', 'login@example.test')
            ->assertJsonPath('user.role.id', $roleId)
            ->assertJsonPath('user.role.name', 'Member');

        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('email', 'login@example.test')
            ->assertJsonPath('role.name', 'Member');
    }

    public function test_wrong_password_returns_unauthorized_without_issuing_a_token(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnauthorized();

        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_missing_credentials_return_validation_errors(): void
    {
        $this->postJson('/api/login', [])
            ->assertUnprocessable()
            ->assertInvalid(['email', 'password']);
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth-token');

        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully.');

        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        app('auth')->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->getJson('/api/user')
            ->assertUnauthorized();
    }

    public function test_logout_requires_authentication(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_system_owner_can_view_admin_users_only(): void
    {
        $systemOwner = User::factory()->create(['role_id' => 1]);
        User::factory()->create([
            'firstname' => 'Admin',
            'email' => 'admin@example.test',
            'role_id' => 2,
        ]);
        User::factory()->create([
            'firstname' => 'Member',
            'email' => 'member@example.test',
            'role_id' => 3,
        ]);
        $token = $systemOwner->createToken('auth-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.email', 'admin@example.test')
            ->assertJsonMissingPath('users.0.password');
    }

    public function test_admin_can_view_member_users_only(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        User::factory()->create([
            'firstname' => 'Member',
            'email' => 'member@example.test',
            'role_id' => 3,
        ]);
        User::factory()->create([
            'firstname' => 'Other Admin',
            'email' => 'admin@example.test',
            'role_id' => 2,
        ]);
        $token = $admin->createToken('auth-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.email', 'member@example.test');
    }

    public function test_member_is_forbidden_from_viewing_users(): void
    {
        $member = User::factory()->create(['role_id' => 3]);
        $token = $member->createToken('auth-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users')
            ->assertForbidden();
    }

    public function test_users_route_requires_authentication(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
    }
}

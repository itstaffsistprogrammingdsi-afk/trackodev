<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HrdRoleRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_hrd_role_is_not_present_after_migrations_and_seeding(): void
    {
        $this->assertFalse(
            Role::query()
                ->where('name', 'hrd')
                ->where('guard_name', 'web')
                ->exists()
        );
    }

    public function test_hrd_users_are_moved_to_user_when_removal_migration_runs(): void
    {
        $hrd = Role::create(['name' => 'hrd', 'guard_name' => 'web']);
        $hrd->syncPermissions(['workspace.view']);

        $user = User::factory()->create();
        $user->assignRole($hrd);

        $migration = require database_path(
            'migrations/2026_12_04_000002_remove_hrd_role.php'
        );
        $migration->up();

        $this->assertFalse(
            Role::query()
                ->where('name', 'hrd')
                ->where('guard_name', 'web')
                ->exists()
        );

        $user->refresh();

        $this->assertTrue($user->hasRole(User::ROLE_USER));
        $this->assertFalse($user->hasRole('hrd'));
    }

    public function test_hrd_name_cannot_be_used_for_a_new_custom_role(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/roles', [
            'name' => 'hrd',
            'label' => 'HRD',
            'permissions' => ['workspace.view'],
        ])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_SUPER_ADMIN);

        return $user;
    }
}

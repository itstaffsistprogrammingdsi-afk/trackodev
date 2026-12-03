<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolePermissionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_super_admin_can_list_roles_with_permission_catalog(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $response = $this->getJson('/api/roles')->assertOk();

        $response->assertJsonPath('data.roles.0.name', 'super_admin');
        $response->assertJsonStructure([
            'data' => [
                'roles' => [[
                    'id', 'name', 'label', 'description',
                    'is_super_admin', 'is_locked',
                    'user_count', 'permission_count', 'permissions',
                ]],
                'permission_catalog',
                'dependencies',
                'total_permissions',
            ],
        ]);

        $this->assertContains('workspace.update', $response->json('data.roles.0.permissions'));
        $this->assertArrayHasKey('workspace.update', $response->json('data.dependencies'));
    }

    public function test_non_super_admin_cannot_list_roles(): void
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_USER);

        Sanctum::actingAs($user);

        $this->getJson('/api/roles')->assertForbidden();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_SUPER_ADMIN);

        return $user;
    }
}

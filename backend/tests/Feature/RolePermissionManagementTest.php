<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\PermissionCatalog;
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

    public function test_super_admin_can_update_role_permissions(): void
    {
        $role = Role::findByName('manager', 'web');
        Sanctum::actingAs($this->superAdmin());

        $response = $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['workspace.view', 'workspace.update'],
        ])->assertOk();

        $this->assertTrue($role->fresh()->hasPermissionTo('workspace.update'));
        $this->assertTrue($role->fresh()->hasPermissionTo('workspace.view'));
        $this->assertContains('workspace.update', $response->json('data.permissions'));
    }

    public function test_role_permissions_include_transitive_dependencies(): void
    {
        $role = Role::findByName('manager', 'web');
        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['card.view'],
        ])->assertOk();

        $names = $role->fresh()->permissions->pluck('name');

        $this->assertTrue($names->contains('card.view'));
        $this->assertTrue($names->contains('campaign.view'));
        $this->assertTrue($names->contains('board.view'));
    }

    public function test_super_admin_role_cannot_be_updated(): void
    {
        $role = Role::findByName('super_admin', 'web');
        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['workspace.view'],
        ])->assertForbidden();
    }

    public function test_role_must_keep_at_least_one_permission(): void
    {
        $role = Role::findByName('manager', 'web');
        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => [],
        ])->assertStatus(422);
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $role = Role::findByName('manager', 'web');
        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['does.not.exist'],
        ])->assertStatus(422);
    }

    public function test_role_update_is_audited_with_null_entity_id(): void
    {
        $role = Role::findByName('manager', 'web');
        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['workspace.view'],
        ])->assertOk();

        $log = ActivityLog::query()
            ->where('entity_type', 'role')
            ->where('action', 'permissions_updated')
            ->latest()
            ->first();

        $this->assertNotNull($log);
        $this->assertNull($log->entity_id);
        $this->assertSame('manager', $log->meta['role_name']);
        $this->assertContains('workspace.update', $log->meta['removed']);
    }

    public function test_role_logs_are_hidden_from_dashboard_activities(): void
    {
        $admin = $this->superAdmin();

        ActivityLog::create([
            'user_id' => $admin->id,
            'entity_type' => 'role',
            'entity_id' => null,
            'action' => 'permissions_updated',
            'description' => 'Mengubah akses role Manager',
        ]);

        ActivityLog::create([
            'user_id' => $admin->id,
            'entity_type' => 'campaign',
            'entity_id' => null,
            'action' => 'created',
            'description' => 'Membuat campaign',
        ]);

        Sanctum::actingAs($admin);

        $types = collect(
            $this->getJson('/api/dashboard/activities')->assertOk()->json('activities.data')
        )->pluck('entity_type');

        $this->assertNotContains('role', $types);
        $this->assertContains('campaign', $types);
    }

    public function test_role_logs_are_hidden_from_report_activity_logs(): void
    {
        $admin = $this->superAdmin();
        $target = User::factory()->create();

        ActivityLog::create([
            'user_id' => $target->id,
            'entity_type' => 'role',
            'entity_id' => null,
            'action' => 'permissions_updated',
            'description' => 'Mengubah akses role Manager',
        ]);

        ActivityLog::create([
            'user_id' => $target->id,
            'entity_type' => 'campaign',
            'entity_id' => null,
            'action' => 'created',
            'description' => 'Membuat campaign',
        ]);

        Sanctum::actingAs($admin);

        $types = collect(
            $this->getJson("/api/reports/users/{$target->id}/activity-logs")
                ->assertOk()
                ->json('data')
        )->pluck('entity_type');

        $this->assertNotContains('role', $types);
        $this->assertContains('campaign', $types);
    }

    public function test_seeder_preserves_customized_role_permissions(): void
    {
        $manager = Role::findByName('manager', 'web');
        $manager->syncPermissions(['workspace.view']);

        $this->seed(PermissionSeeder::class);

        $names = $manager->fresh()->permissions->pluck('name')->all();

        $this->assertSame(['workspace.view'], $names);

        $superAdmin = Role::findByName('super_admin', 'web');
        $allPermissions = Permission::where('guard_name', 'web')->pluck('name')->all();
        $this->assertTrue($superAdmin->hasAllPermissions($allPermissions));
    }

    public function test_user_mention_and_bypass_do_not_require_user_view(): void
    {
        $this->assertSame([], PermissionCatalog::dependenciesFor('user.mention'));
        $this->assertSame([], PermissionCatalog::dependenciesFor('user.bypass'));
        $this->assertSame([], PermissionCatalog::dependenciesFor('campaign.view'));
    }

    public function test_non_super_admin_cannot_update_role(): void
    {
        $role = Role::findByName('manager', 'web');
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_USER);

        Sanctum::actingAs($user);

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['workspace.view'],
        ])->assertForbidden();

        $this->assertTrue($role->fresh()->hasPermissionTo('workspace.update'));
    }

    public function test_user_with_updated_role_gets_new_permission(): void
    {
        $role = Role::findByName('manager', 'web');
        $user = User::factory()->create();
        $user->assignRole('manager');

        Sanctum::actingAs($this->superAdmin());

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['workspace.view', 'workspace.update'],
        ])->assertOk();

        $this->assertTrue($user->fresh()->can('workspace.update'));
        $this->assertTrue($user->fresh()->hasPermissionTo('workspace.view'));
    }

    public function test_dependency_map_only_contains_existing_permissions_and_no_self_reference(): void
    {
        Permission::firstOrCreate(['name' => 'custom.export', 'guard_name' => 'web']);
        Sanctum::actingAs($this->superAdmin());

        $response = $this->getJson('/api/roles')->assertOk();
        $dependencies = $response->json('data.dependencies');

        $this->assertArrayHasKey('custom.export', $dependencies);
        $this->assertNotContains('custom.view', $dependencies['custom.export']);
        $this->assertSame([], $dependencies['campaign.view']);

        $role = Role::findByName('manager', 'web');

        $this->putJson("/api/roles/{$role->id}", [
            'permissions' => ['custom.export'],
        ])->assertOk();
    }

    public function test_super_admin_payload_contains_all_permissions(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $response = $this->getJson('/api/roles')->assertOk();

        $this->assertCount(
            $response->json('data.total_permissions'),
            $response->json('data.roles.0.permissions'),
        );
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_SUPER_ADMIN);

        return $user;
    }
}

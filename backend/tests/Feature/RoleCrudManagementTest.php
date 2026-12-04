<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleCrudManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_super_admin_can_create_custom_role_with_access(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $response = $this->postJson('/api/roles', [
            'name' => 'Content Editor',
            'label' => 'Content Editor',
            'description' => 'Mengelola konten campaign.',
            'permissions' => ['workspace.view'],
        ])->assertCreated();

        $response
            ->assertJsonPath('data.name', 'content_editor')
            ->assertJsonPath('data.label', 'Content Editor')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.is_custom', true)
            ->assertJsonPath('data.can_edit_name', true)
            ->assertJsonPath('data.can_delete', true);

        $role = Role::findByName('content_editor', 'web');

        $this->assertSame('Mengelola konten campaign.', $role->description);
        $this->assertTrue($role->hasPermissionTo('workspace.view'));

        $this->assertDatabaseHas('activity_logs', [
            'entity_type' => 'role',
            'action' => 'created',
        ]);
    }

    public function test_custom_role_requires_at_least_one_permission(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/roles', [
            'name' => 'content_editor',
            'label' => 'Content Editor',
            'permissions' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('permissions');
    }

    public function test_custom_role_name_cannot_use_system_role_name(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/roles', [
            'name' => 'manager',
            'label' => 'Manager Custom',
            'permissions' => ['workspace.view'],
        ])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_custom_role_name_must_be_unique(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->createCustomRole('content_editor');

        $this->postJson('/api/roles', [
            'name' => 'content_editor',
            'label' => 'Content Editor 2',
            'permissions' => ['workspace.view'],
        ])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_super_admin_can_update_custom_role_metadata_and_name(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $role = $this->createCustomRole('content_editor', ['workspace.view']);

        $this->putJson("/api/roles/{$role->id}", [
            'name' => 'content_manager',
            'label' => 'Content Manager',
            'description' => 'Mengelola seluruh konten.',
        ])->assertOk()
            ->assertJsonPath('data.name', 'content_manager')
            ->assertJsonPath('data.label', 'Content Manager')
            ->assertJsonPath('data.description', 'Mengelola seluruh konten.');

        $role->refresh();

        $this->assertSame('content_manager', $role->name);
        $this->assertSame('Content Manager', $role->label);
        $this->assertTrue($role->hasPermissionTo('workspace.view'));

        $this->assertDatabaseHas('activity_logs', [
            'entity_type' => 'role',
            'action' => 'updated',
        ]);
    }

    public function test_system_role_name_cannot_be_changed_but_metadata_can(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $role = Role::findByName('manager', 'web');

        $this->putJson("/api/roles/{$role->id}", [
            'name' => 'manager_custom',
            'label' => 'Manager Divisi',
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->putJson("/api/roles/{$role->id}", [
            'label' => 'Manager Divisi',
            'description' => 'Deskripsi baru.',
        ])->assertOk()
            ->assertJsonPath('data.label', 'Manager Divisi')
            ->assertJsonPath('data.description', 'Deskripsi baru.')
            ->assertJsonPath('data.is_system', true)
            ->assertJsonPath('data.can_edit_name', false);
    }

    public function test_super_admin_can_delete_custom_role_without_users(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $role = $this->createCustomRole('content_editor');
        $roleId = $role->id;

        $this->deleteJson("/api/roles/{$roleId}")
            ->assertOk()
            ->assertJsonPath('message', 'Role berhasil dihapus.');

        $this->assertDatabaseMissing('roles', ['id' => $roleId]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $roleId]);

        $this->assertDatabaseHas('activity_logs', [
            'entity_type' => 'role',
            'action' => 'deleted',
        ]);
    }

    public function test_system_role_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $role = Role::findByName('manager', 'web');

        $this->deleteJson("/api/roles/{$role->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }

    public function test_role_with_assigned_users_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $role = $this->createCustomRole('content_editor');
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->deleteJson("/api/roles/{$role->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }

    public function test_role_list_exposes_crud_flags_and_custom_roles(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->createCustomRole('content_editor');

        $response = $this->getJson('/api/roles')->assertOk();
        $roles = collect($response->json('data.roles'))->keyBy('name');

        $this->assertFalse($roles['content_editor']['is_system']);
        $this->assertTrue($roles['content_editor']['can_edit_name']);
        $this->assertTrue($roles['content_editor']['can_delete']);

        $this->assertTrue($roles['manager']['is_system']);
        $this->assertFalse($roles['manager']['can_edit_name']);
        $this->assertFalse($roles['manager']['can_delete']);
        $this->assertTrue($roles['super_admin']['is_locked']);
    }

    public function test_role_options_endpoint_lists_dynamic_roles(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->createCustomRole('content_editor');

        $response = $this->getJson('/api/roles/options')->assertOk();
        $roles = collect($response->json('data'))->keyBy('name');

        $this->assertSame('Content Editor', $roles['content_editor']['label']);
        $this->assertFalse($roles['content_editor']['is_system']);
        $this->assertTrue($roles['manager']['is_system']);
        $this->assertTrue($roles['super_admin']['is_locked']);
    }

    public function test_custom_role_can_be_assigned_through_user_management(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->createCustomRole('content_editor');

        $this->postJson('/api/users', [
            'name' => 'Custom Role User',
            'email' => 'custom-role@example.com',
            'password' => 'password123',
            'role' => 'content_editor',
        ])->assertCreated();

        $user = User::query()->where('email', 'custom-role@example.com')->firstOrFail();

        $this->assertTrue($user->hasRole('content_editor'));
    }

    public function test_non_super_admin_cannot_create_update_or_delete_roles(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $manager = Role::findByName('manager', 'web');
        $custom = $this->createCustomRole('content_editor');

        $user = User::factory()->create();
        $user->assignRole(User::ROLE_USER);
        Sanctum::actingAs($user);

        $this->postJson('/api/roles', [
            'name' => 'another_role',
            'label' => 'Another Role',
            'permissions' => ['workspace.view'],
        ])->assertForbidden();

        $this->putJson("/api/roles/{$manager->id}", [
            'label' => 'Tidak boleh',
        ])->assertForbidden();

        $this->deleteJson("/api/roles/{$custom->id}")->assertForbidden();
    }

    private function createCustomRole(string $name, array $permissions = ['workspace.view']): Role
    {
        $response = $this->postJson('/api/roles', [
            'name' => $name,
            'label' => str($name)->replace('_', ' ')->title()->toString(),
            'description' => 'Role untuk pengujian.',
            'permissions' => $permissions,
        ])->assertCreated();

        return Role::findOrFail($response->json('data.id'));
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_SUPER_ADMIN);

        return $user;
    }
}

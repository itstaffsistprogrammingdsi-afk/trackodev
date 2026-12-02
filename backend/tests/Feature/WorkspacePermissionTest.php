<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkspacePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_division_member_without_permission_cannot_update_workspace(): void
    {
        [$division, $workspace] = $this->workspaceScenario();
        $member = $this->divisionUser($division, 'Anggota Biasa');

        Sanctum::actingAs($member);

        $this->putJson("/api/workspaces/{$workspace->id}", [
            'name' => 'Nama Baru',
        ])->assertForbidden();
    }

    public function test_division_member_with_update_permission_can_update_workspace(): void
    {
        [$division, $workspace] = $this->workspaceScenario();
        $member = $this->divisionUser($division, 'Editor Workspace');
        $member->givePermissionTo('workspace.update');

        Sanctum::actingAs($member);

        $this->putJson("/api/workspaces/{$workspace->id}", [
            'name' => 'Nama Baru',
        ])->assertOk();

        $this->assertDatabaseHas('workspaces', [
            'id' => $workspace->id,
            'name' => 'Nama Baru',
        ]);
    }

    public function test_workspace_permission_does_not_cross_division_boundary(): void
    {
        [, $workspace] = $this->workspaceScenario();
        $outsiderDivision = $this->createDivision('Divisi Lain');
        $outsider = $this->divisionUser($outsiderDivision, 'Editor Divisi Lain');
        $outsider->givePermissionTo('workspace.update');

        Sanctum::actingAs($outsider);

        $this->putJson("/api/workspaces/{$workspace->id}", [
            'name' => 'Nama Tidak Sah',
        ])->assertForbidden();
    }

    public function test_division_member_with_delete_permission_can_delete_workspace(): void
    {
        [$division, $workspace] = $this->workspaceScenario();
        $member = $this->divisionUser($division, 'Penghapus Workspace');
        $member->givePermissionTo('workspace.delete');

        Sanctum::actingAs($member);

        $this->deleteJson("/api/workspaces/{$workspace->id}")->assertOk();

        $this->assertDatabaseMissing('workspaces', ['id' => $workspace->id]);
    }

    public function test_division_member_with_create_permission_can_create_workspace(): void
    {
        $division = $this->createDivision('DM');
        $member = $this->divisionUser($division, 'Pembuat Workspace');
        $member->givePermissionTo('workspace.create');

        Sanctum::actingAs($member);

        $this->postJson("/api/divisions/{$division->id}/workspaces", [
            'name' => 'Workspace Baru',
        ])->assertCreated();

        $this->assertDatabaseHas('workspaces', [
            'division_id' => $division->id,
            'name' => 'Workspace Baru',
        ]);
    }

    /**
     * @return array{0: Division, 1: Workspace}
     */
    private function workspaceScenario(): array
    {
        $division = $this->createDivision('DKV');

        $workspace = Workspace::create([
            'division_id' => $division->id,
            'name' => 'Workspace DKV',
        ]);

        return [$division, $workspace];
    }

    private function divisionUser(Division $division, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(User::ROLE_USER);
        $division->users()->attach($user->id, ['role' => 'member']);

        return $user;
    }

    private function createDivision(string $name): Division
    {
        return Division::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        ]);
    }
}

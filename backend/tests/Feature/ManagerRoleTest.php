<?php

namespace Tests\Feature;

use App\Models\Board;
use App\Models\Campaign;
use App\Models\Card;
use App\Models\Division;
use App\Models\Label;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManagerRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_manager_and_spv_have_full_division_access(): void
    {
        foreach ([User::ROLE_MANAGER, User::ROLE_SPV] as $role) {
            [$leader, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $workspace = $this->workspaceInDivision($division);
            $campaign = $this->campaignInWorkspace($workspace);

            Sanctum::actingAs($leader);

            $this->postJson("/api/divisions/{$division->id}/workspaces", [
                'name' => "Workspace {$role}",
            ])->assertCreated();

            $this->putJson("/api/campaigns/{$campaign->id}", [
                'description' => "Diubah {$role}.",
            ])->assertOk();

            $this->putJson("/api/workspaces/{$workspace->id}", [
                'description' => "Dikelola {$role}.",
            ])->assertOk();

            $this->putJson("/api/divisions/{$division->id}", [
                'description' => "Divisi dikelola {$role}.",
            ])->assertOk();

            $this->getJson("/api/workspaces/{$workspace->id}/campaigns")
                ->assertOk()
                ->assertJsonFragment(['id' => $campaign->id]);
        }
    }

    public function test_manager_and_spv_can_access_reports(): void
    {
        foreach ([User::ROLE_MANAGER, User::ROLE_SPV] as $role) {
            [$leader, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $this->workspaceInDivision($division);

            Sanctum::actingAs($leader);

            $this->getJson('/api/reports/filters-options')->assertOk();
            $this->getJson('/api/reports/users')->assertOk();
            $this->getJson('/api/reports/summary')->assertOk();
        }
    }

    public function test_manager_and_spv_can_manage_division_members(): void
    {
        foreach ([User::ROLE_MANAGER, User::ROLE_SPV] as $role) {
            [$leader, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $target = User::factory()->create(['name' => "Target {$role}"]);
            $target->assignRole(User::ROLE_USER);

            Sanctum::actingAs($leader);

            $this->postJson("/api/divisions/{$division->id}/members", [
                'user_id' => $target->id,
                'role' => 'member',
            ])->assertOk();

            $this->assertTrue($target->fresh()->inDivision($division->id));

            $this->putJson("/api/divisions/{$division->id}/members/{$target->id}", [
                'role' => 'admin',
            ])->assertOk();

            $this->deleteJson("/api/divisions/{$division->id}/members/{$target->id}")
                ->assertOk();
        }
    }

    public function test_admin_and_koordinator_have_operational_crud_but_no_delete_or_master_management(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_KOORDINATOR] as $role) {
            [$operator, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $workspace = $this->workspaceInDivision($division);
            $campaign = $this->campaignInWorkspace($workspace);
            $board = $campaign->boards()->first();
            $card = $this->cardInBoard($board, $operator);
            $label = Label::create([
                'name' => "Label {$role}",
                'slug' => "label-{$role}",
                'color' => '#2563eb',
            ]);

            Sanctum::actingAs($operator);

            // Boleh create/update operasional.
            $this->putJson("/api/campaigns/{$campaign->id}", [
                'description' => "Diubah {$role}.",
            ])->assertOk();

            $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
                'name' => "Campaign Baru {$role}",
                'type' => 'group',
            ])->assertCreated();

            $memberCandidate = User::factory()->create();
            $memberCandidate->assignRole(User::ROLE_USER);

            $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
                'name' => "Campaign Dengan Member {$role}",
                'type' => 'group',
                'member_ids' => [$memberCandidate->id],
            ])->assertForbidden();

            $this->postJson("/api/campaigns/{$campaign->id}/boards", [
                'name' => "Board Baru {$role}",
                'type' => 'todo',
            ])->assertCreated();

            $this->putJson("/api/cards/{$card->id}", [
                'description' => "Card diubah {$role}.",
            ])->assertOk();

            // Tidak boleh delete data.
            $this->deleteJson("/api/campaigns/{$campaign->id}")->assertForbidden();
            $this->deleteJson("/api/boards/{$board->id}")->assertForbidden();
            $this->deleteJson("/api/cards/{$card->id}")->assertForbidden();
            $this->deleteJson("/api/labels/{$label->id}")->assertForbidden();

            // Tidak boleh kelola master/struktur/anggota.
            $this->postJson("/api/divisions/{$division->id}/workspaces", [
                'name' => "Workspace Terlarang {$role}",
            ])->assertForbidden();

            $this->putJson("/api/workspaces/{$workspace->id}", [
                'description' => 'Tidak boleh.',
            ])->assertForbidden();

            $this->putJson("/api/divisions/{$division->id}", [
                'description' => 'Tidak boleh.',
            ])->assertForbidden();

            $member = User::factory()->create();
            $member->assignRole(User::ROLE_USER);

            $this->postJson("/api/divisions/{$division->id}/members", [
                'user_id' => $member->id,
                'role' => 'member',
            ])->assertForbidden();

            $this->postJson("/api/campaigns/{$campaign->id}/members", [
                'user_id' => $member->id,
            ])->assertForbidden();

            $this->postJson('/api/labels', [
                'name' => "Master Label {$role}",
            ])->assertForbidden();

            $this->postJson('/api/brands', [
                'name' => "Master Brand {$role}",
                'campaign_id' => $campaign->id,
            ])->assertForbidden();
        }
    }

    public function test_admin_and_koordinator_get_read_preview_export_report_but_not_qc_or_activity_log(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_KOORDINATOR] as $role) {
            [$operator, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $this->workspaceInDivision($division);

            Sanctum::actingAs($operator);

            $this->getJson('/api/reports/filters-options')->assertOk();
            $this->getJson('/api/reports/users')->assertOk();

            foreach ([
                'report.view',
                'report.preview',
                'report.preview.pdf',
                'report.export',
                'report.export.pdf',
                'report.export.excel',
            ] as $permission) {
                $this->assertTrue($operator->can($permission), "{$role} seharusnya memiliki {$permission}.");
            }

            foreach (['report.qc', 'report.activity.view'] as $permission) {
                $this->assertFalse($operator->can($permission), "{$role} tidak boleh memiliki {$permission}.");
            }
        }
    }

    public function test_super_admin_can_assign_spv_and_koordinator_through_user_management(): void
    {
        $superAdmin = $this->userWithRole(User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        foreach ([User::ROLE_SPV, User::ROLE_KOORDINATOR] as $role) {
            $email = "{$role}-".Str::lower(Str::random(8)).'@example.test';

            $response = $this->postJson('/api/users', [
                'name' => Str::headline($role),
                'email' => $email,
                'password' => 'PasswordBaru123',
                'role' => $role,
            ])->assertCreated();

            $this->assertContains($role, $response->json('data.roles'));

            $userId = $response->json('data.id');
            $this->assertNotNull(User::query()->find($userId));
            $this->assertTrue(User::query()->findOrFail($userId)->hasRole($role));
        }
    }

    public function test_role_permissions_reflect_the_new_hierarchy(): void
    {
        $manager = $this->userWithRole(User::ROLE_MANAGER);
        $spv = $this->userWithRole(User::ROLE_SPV);
        $admin = $this->userWithRole(User::ROLE_ADMIN);
        $koordinator = $this->userWithRole(User::ROLE_KOORDINATOR);

        foreach ([$manager, $spv] as $leader) {
            foreach ([
                'campaign.view', 'campaign.create', 'campaign.update', 'campaign.delete',
                'workspace.create', 'workspace.update', 'workspace.delete',
                'division.view', 'division.update', 'division.member.add',
                'card.view', 'card.create', 'card.update', 'card.delete',
                'report.view', 'report.qc', 'report.export', 'report.activity.view',
                'label.create', 'brand.create', 'form.create', 'form.delete',
            ] as $permission) {
                $this->assertTrue($leader->can($permission), "{$leader->name} seharusnya memiliki {$permission}.");
            }

            $this->assertTrue($leader->managesDivision());
            $this->assertTrue($leader->hasDivisionScope());
            $this->assertTrue($leader->isDivisionAdmin());
        }

        foreach ([$admin, $koordinator] as $operator) {
            foreach ([
                'campaign.view', 'campaign.create', 'campaign.update',
                'board.create', 'board.update', 'card.view', 'card.create',
                'card.update', 'card.assign', 'comment.create', 'comment.update',
                'checklist.create', 'checklist.update', 'subtask.create',
                'form.create', 'form.update', 'form.field.create', 'form.field.update',
                'report.view', 'report.preview', 'report.export',
            ] as $permission) {
                $this->assertTrue($operator->can($permission), "{$operator->name} seharusnya memiliki {$permission}.");
            }

            foreach ([
                'campaign.delete', 'board.delete', 'card.delete', 'label.delete',
                'brand.delete', 'attachment.delete', 'comment.delete',
                'checklist.delete', 'subtask.delete', 'form.delete', 'form.field.delete',
                'division.update', 'division.member.add', 'division.member.update',
                'division.member.remove', 'workspace.create', 'workspace.update',
                'workspace.member.add', 'campaign.member.add', 'campaign.member.remove',
                'label.create', 'label.update', 'brand.create', 'brand.update',
                'task.view', 'task.create', 'task.update', 'task.delete', 'task.assign',
                'user.bypass', 'report.qc', 'report.activity.view',
            ] as $permission) {
                $this->assertFalse($operator->can($permission), "{$operator->name} tidak boleh memiliki {$permission}.");
            }

            $this->assertFalse($operator->managesDivision());
            $this->assertTrue($operator->hasDivisionScope());
            $this->assertTrue($operator->isDivisionAdmin());
        }

        // Admin & Koordinator sengaja identik.
        $this->assertEquals(
            $admin->getAllPermissions()->pluck('name')->sort()->values()->all(),
            $koordinator->getAllPermissions()->pluck('name')->sort()->values()->all(),
        );

        // Permission istimewa tetap eksklusif Super Admin.
        foreach ([$manager, $spv, $admin, $koordinator] as $role) {
            foreach (['user.view', 'user.create', 'user.delete', 'profile.view', 'division.view_all'] as $permission) {
                $this->assertFalse($role->can($permission), "{$role->name} tidak boleh memiliki {$permission}.");
            }
        }
    }

    public function test_admin_and_koordinator_are_limited_to_their_division_scope(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_KOORDINATOR] as $role) {
            [$operator, $division] = $this->userInDivisionWithRole(Str::headline($role), $role);
            $otherDivision = $this->createDivision("Lain {$role}");
            $otherUser = $this->userInDivisionWithRole("Lain {$role}", User::ROLE_USER, $otherDivision)[0];

            $ownWorkspace = $this->workspaceInDivision($division);
            $ownCampaign = $this->campaignInWorkspace($ownWorkspace);
            $foreignWorkspace = $this->workspaceInDivision($otherDivision);
            $foreignCampaign = $this->campaignInWorkspace($foreignWorkspace);

            Sanctum::actingAs($operator);

            $this->getJson("/api/campaigns/{$ownCampaign->id}")->assertOk();
            $this->getJson("/api/campaigns/{$foreignCampaign->id}")->assertForbidden();
            $this->getJson("/api/reports/users/{$otherUser->id}/cards")->assertForbidden();
        }
    }

    /**
     * @return array{0: User, 1: Division}
     */
    private function userInDivisionWithRole(string $name, string $role, ?Division $division = null): array
    {
        $division ??= $this->createDivision($name);

        $user = User::factory()->create(['name' => "{$name} Divisi"]);
        $user->assignRole($role);
        $division->users()->attach($user->id, ['role' => 'member']);

        return [$user, $division];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function workspaceInDivision(Division $division): Workspace
    {
        return Workspace::create([
            'division_id' => $division->id,
            'name' => "Workspace {$division->name}",
        ]);
    }

    private function campaignInWorkspace(Workspace $workspace): Campaign
    {
        $campaign = Campaign::create([
            'workspace_id' => $workspace->id,
            'created_by' => User::factory()->create()->id,
            'name' => 'Campaign Divisi',
            'type' => 'group',
        ]);

        Board::create([
            'campaign_id' => $campaign->id,
            'name' => 'Todo',
            'type' => 'todo',
            'order' => 1,
            'color' => '#0ea5e9',
        ]);

        return $campaign;
    }

    private function cardInBoard(Board $board, User $creator): Card
    {
        return Card::create([
            'board_id' => $board->id,
            'campaign_id' => $board->campaign_id,
            'title' => 'Card Operasional',
            'created_by' => $creator->id,
            'order' => 1,
            'status' => 'todo',
        ]);
    }

    private function createDivision(string $name): Division
    {
        return Division::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        ]);
    }
}

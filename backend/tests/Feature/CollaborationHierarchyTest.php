<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\Notification;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollaborationHierarchyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_staff_assignment_candidates_include_users_across_divisions(): void
    {
        [$itStaff, $dkvLeader, $dkvStaff] = $this->createCollaborationUsers();
        Sanctum::actingAs($itStaff);

        // Kebijakan lintas divisi (hasil UAT): staff dapat melihat dan memilih
        // user dari divisi mana pun, bukan hanya pimpinan division tujuan.
        $this->getJson('/api/users/mentionable?search=DKV&collaborator=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvLeader->id])
            ->assertJsonFragment(['id' => $dkvStaff->id]);

        $this->getJson('/api/users/assignment-candidates')
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvLeader->id])
            ->assertJsonFragment(['id' => $dkvStaff->id]);

        Sanctum::actingAs($dkvLeader);
        $this->getJson('/api/users/assignment-candidates')
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvStaff->id]);
    }

    public function test_staff_can_collaborate_directly_across_divisions(): void
    {
        [$itStaff, $dkvLeader, $dkvStaff, $itDivision] = $this->createCollaborationUsers();
        $workspace = $itDivision->workspaces()->create(['name' => 'Kolaborasi IT DKV']);

        Sanctum::actingAs($itStaff);

        $campaignResponse = $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
            'name' => 'Kolaborasi langsung Staff',
            'type' => 'group',
            'member_ids' => [$dkvStaff->id],
        ])->assertCreated();

        $campaignId = $campaignResponse->json('data.id');
        $this->assertDatabaseHas('campaign_user', [
            'campaign_id' => $campaignId,
            'user_id' => $dkvStaff->id,
        ]);

        $campaign = \App\Models\Campaign::findOrFail($campaignId);
        $card = $campaign->boards()->firstOrFail()->cards()->create([
            'title' => 'Desain materi',
            'created_by' => $itStaff->id,
            'order' => 1,
            'status' => 'todo',
        ]);

        $this->postJson("/api/cards/{$card->id}/assign", ['user_id' => $dkvStaff->id])
            ->assertOk();

        $this->assertDatabaseHas('card_user', [
            'card_id' => $card->id,
            'user_id' => $dkvStaff->id,
        ]);

        // Copy mirror lintas divisi dibuat otomatis di division DKV.
        $this->assertDatabaseHas('cards', [
            'parent_card_id' => $card->id,
            'is_cross_division_copy' => true,
        ]);

        // Guard tersisa: user tanpa division tetap ditolak.
        $outsider = User::factory()->create(['name' => 'Tanpa Division']);
        $outsider->assignRole(User::ROLE_USER);

        $this->postJson("/api/cards/{$card->id}/assign", ['user_id' => $outsider->id])
            ->assertForbidden();

        // Admin divisi LAIN yang tidak terkait (bukan divisi asal assignee)
        // tetap tidak punya akses ke card (otorisasi card tetap berlaku).
        // Catatan: admin divisi asal assignee memang sengaja di-auto-join
        // agar bisa memonitoring pekerjaan anggotanya.
        $hrLeader = User::factory()->create(['name' => 'Admin HR']);
        $hrLeader->assignRole(User::ROLE_ADMIN);
        $hrDivision = $this->createDivision('HR');
        $hrDivision->users()->attach($hrLeader->id, ['role' => 'admin']);

        Sanctum::actingAs($hrLeader);

        $this->postJson("/api/cards/{$card->id}/assign", ['user_id' => $dkvStaff->id])
            ->assertForbidden();

        // Setelah diundang, pimpinan division bisa saling assign lintas divisi.
        Sanctum::actingAs($itStaff);

        $this->postJson("/api/cards/{$card->id}/assign", ['user_id' => $dkvLeader->id])
            ->assertOk();

        Sanctum::actingAs($dkvLeader);

        $this->postJson("/api/cards/{$card->id}/assign", ['user_id' => $dkvStaff->id])
            ->assertOk();
    }

    public function test_super_admin_can_search_all_users_as_campaign_collaborators(): void
    {
        [$itStaff, , $dkvStaff] = $this->createCollaborationUsers();
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);

        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/users/mentionable?search='.$dkvStaff->email.'&collaborator=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvStaff->id]);

        $this->getJson('/api/users/mentionable?search='.$itStaff->email.'&collaborator=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $itStaff->id]);
    }

    public function test_super_admin_can_add_user_without_division_to_campaign(): void
    {
        [$itStaff, , , $itDivision] = $this->createCollaborationUsers();
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        $unassignedUser = User::factory()->create(['name' => 'User Tanpa Division']);
        $unassignedUser->assignRole(User::ROLE_USER);
        $workspace = $itDivision->workspaces()->create(['name' => 'Campaign Global']);

        Sanctum::actingAs($superAdmin);

        $campaignId = $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
            'name' => 'Campaign Global',
            'type' => 'group',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/campaigns/{$campaignId}/members", [
            'user_id' => $unassignedUser->id,
        ])->assertOk();

        $this->assertDatabaseHas('campaign_user', [
            'campaign_id' => $campaignId,
            'user_id' => $unassignedUser->id,
        ]);
    }

    public function test_admin_can_search_members_across_divisions_for_campaign(): void
    {
        [, $dkvLeader, $dkvStaff, $itDivision, $dkvDivision] = $this->createCollaborationUsers();

        Sanctum::actingAs($dkvLeader);

        $this->getJson('/api/users/mentionable?search='.$dkvStaff->email.'&collaborator=1&division_id='.$dkvDivision->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvStaff->id]);

        $this->getJson('/api/users/mentionable?search='.$dkvStaff->email.'&collaborator=1&division_id='.$itDivision->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $dkvStaff->id]);
    }

    public function test_manager_can_create_campaign_with_any_member_of_target_division(): void
    {
        [, , $dkvStaff, , $dkvDivision] = $this->createCollaborationUsers();
        $workspace = $dkvDivision->workspaces()->create(['name' => 'Campaign untuk Staff']);
        $dkvManager = $this->managerInDivision($dkvDivision, 'Manager DKV');

        Sanctum::actingAs($dkvManager);

        $response = $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
            'name' => 'Campaign Staff DKV',
            'type' => 'group',
            'member_ids' => [$dkvStaff->id],
        ])->assertCreated();

        $this->assertDatabaseHas('campaign_user', [
            'campaign_id' => $response->json('data.id'),
            'user_id' => $dkvStaff->id,
        ]);
    }

    public function test_manager_can_add_member_from_another_division_to_campaign(): void
    {
        [$itStaff, , , , $dkvDivision] = $this->createCollaborationUsers();
        $workspace = $dkvDivision->workspaces()->create(['name' => 'Campaign Lintas Division']);
        $dkvManager = $this->managerInDivision($dkvDivision, 'Manager DKV');

        Sanctum::actingAs($dkvManager);

        $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
            'name' => 'Campaign Lintas Division',
            'type' => 'group',
            'member_ids' => [$itStaff->id],
        ])->assertCreated()
            ->assertJsonPath('data.members.0.id', $itStaff->id);

        $this->assertDatabaseHas('workspace_user', [
            'workspace_id' => $workspace->id,
            'user_id' => $itStaff->id,
        ]);
    }

    public function test_cross_division_campaign_invite_notifies_source_division_admin(): void
    {
        [$itStaff, , , $itDivision, $dkvDivision] = $this->createCollaborationUsers();
        $itAdmin = User::factory()->create(['name' => 'Admin IT']);
        $itAdmin->assignRole(User::ROLE_ADMIN);
        $itDivision->users()->attach($itAdmin->id, ['role' => 'admin']);
        $workspace = $dkvDivision->workspaces()->create(['name' => 'Campaign Lintas Division']);
        $dkvManager = $this->managerInDivision($dkvDivision, 'Manager DKV');

        Sanctum::actingAs($dkvManager);

        $campaignId = $this->postJson("/api/workspaces/{$workspace->id}/campaigns", [
            'name' => 'Campaign Kolaborasi',
            'type' => 'group',
            'member_ids' => [$itStaff->id],
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $itAdmin->id,
            'type' => 'campaign.cross_division_member_added',
        ]);

        $notification = Notification::query()->where('user_id', $itAdmin->id)->latest()->firstOrFail();
        $this->assertSame($campaignId, $notification->data['campaign_id']);
        $this->assertSame('/workspaces/'.$workspace->id.'/campaigns/'.$campaignId, $notification->action_url);
    }

    public function test_cross_division_admin_can_list_only_campaigns_they_joined(): void
    {
        [, $dkvLeader, , $itDivision] = $this->createCollaborationUsers();
        $superAdmin = User::factory()->create(['name' => 'Super Admin']);
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        $workspace = $itDivision->workspaces()->create(['name' => 'Workspace Lintas Division']);

        $joinedCampaign = $workspace->campaigns()->create([
            'name' => 'IMMODERMA',
            'type' => 'group',
            'created_by' => $superAdmin->id,
        ]);
        $hiddenCampaign = $workspace->campaigns()->create([
            'name' => 'Campaign Internal IT',
            'type' => 'group',
            'created_by' => $superAdmin->id,
        ]);

        // Jalur undangan resmi menyinkronkan membership campaign dan
        // workspace, sehingga user lintas division bisa membuka listing.
        Sanctum::actingAs($superAdmin);
        $this->postJson("/api/campaigns/{$joinedCampaign->id}/members", [
            'user_id' => $dkvLeader->id,
        ])->assertOk();

        Sanctum::actingAs($dkvLeader);

        $response = $this->getJson("/api/workspaces/{$workspace->id}/campaigns")
            ->assertOk();

        $campaignIds = collect($response->json('data'))->pluck('id');
        $this->assertContains($joinedCampaign->id, $campaignIds);
        $this->assertNotContains($hiddenCampaign->id, $campaignIds);
    }

    public function test_user_cannot_list_campaigns_from_unrelated_workspace(): void
    {
        [$itStaff, , , $itDivision] = $this->createCollaborationUsers();
        $workspace = $itDivision->workspaces()->create(['name' => 'Workspace Terbatas']);
        $workspace->campaigns()->create([
            'name' => 'Campaign Terbatas',
            'type' => 'group',
            'created_by' => $itStaff->id,
        ]);

        $outsider = User::factory()->create(['name' => 'Outsider']);
        $outsider->assignRole(User::ROLE_USER);
        Sanctum::actingAs($outsider);

        $this->getJson("/api/workspaces/{$workspace->id}/campaigns")
            ->assertForbidden();
    }

    public function test_legacy_campaign_membership_still_allows_cross_division_listing(): void
    {
        [, $dkvLeader, , $itDivision] = $this->createCollaborationUsers();
        $superAdmin = User::factory()->create(['name' => 'Super Admin']);
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        $workspace = $itDivision->workspaces()->create(['name' => 'Workspace Legacy']);
        $campaign = $workspace->campaigns()->create([
            'name' => 'Campaign Legacy',
            'type' => 'group',
            'created_by' => $superAdmin->id,
        ]);

        // Data sebelum sinkronisasi workspace_user hanya memiliki pivot
        // campaign_user; akses campaign tetap harus dapat dipulihkan.
        $campaign->members()->attach($dkvLeader->id);

        Sanctum::actingAs($dkvLeader);

        $this->getJson("/api/workspaces/{$workspace->id}/campaigns")
            ->assertOk()
            ->assertJsonPath('data.0.id', $campaign->id);
    }

    public function test_leader_schedule_is_not_visible_to_staff_without_explicit_permission(): void
    {
        [$itStaff, $dkvLeader, , $itDivision] = $this->createCollaborationUsers();
        $workspace = $itDivision->workspaces()->create(['name' => 'Jadwal Terbatas']);
        $campaign = $workspace->campaigns()->create([
            'name' => 'Jadwal Leader',
            'created_by' => $itStaff->id,
        ]);
        $campaign->members()->attach([$itStaff->id, $dkvLeader->id]);

        Sanctum::actingAs($itStaff);
        $this->getJson("/api/campaigns/{$campaign->id}/gantt")->assertForbidden();

        $itStaff->givePermissionTo('campaign.gantt.view');
        $this->getJson("/api/campaigns/{$campaign->id}/gantt")->assertOk();
    }

    private function createCollaborationUsers(): array
    {
        $itDivision = $this->createDivision('IT');
        $dkvDivision = $this->createDivision('DKV');

        $itStaff = User::factory()->create(['name' => 'Staff IT']);
        $itStaff->assignRole('user');
        $itDivision->users()->attach($itStaff->id, ['role' => 'member']);

        $dkvLeader = User::factory()->create(['name' => 'Admin DKV']);
        // Data produksi dapat memiliki role sistem admin sementara role pada
        // pivot division_user masih member. Akun tersebut tetap coordinator.
        $dkvLeader->assignRole('admin');
        $dkvDivision->users()->attach($dkvLeader->id, ['role' => 'member']);

        $dkvStaff = User::factory()->create(['name' => 'Staff DKV']);
        $dkvStaff->assignRole('user');
        $dkvDivision->users()->attach($dkvStaff->id, ['role' => 'member']);

        return [$itStaff, $dkvLeader, $dkvStaff, $itDivision, $dkvDivision];
    }

    private function managerInDivision(Division $division, string $name): User
    {
        $manager = User::factory()->create(['name' => $name]);
        $manager->assignRole(User::ROLE_MANAGER);
        $division->users()->attach($manager->id, ['role' => 'member']);

        return $manager;
    }

    private function createDivision(string $name): Division
    {
        return Division::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        ]);
    }
}

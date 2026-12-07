<?php

namespace Tests\Feature;

use App\Models\Board;
use App\Models\Campaign;
use App\Models\Card;
use App\Models\Division;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CampaignCardScopeTest extends TestCase
{
    use RefreshDatabase;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_regular_campaign_member_only_sees_own_assigned_and_created_cards(): void
    {
        [$risa, $other, $owner, $campaign, $board] = $this->scenario();

        $assigned = $this->card($board, 'Risa assigned', $other, $risa, now()->subDay());
        $created = $this->card($board, 'Risa created', $risa, $other, now()->subDay());
        $otherCard = $this->card($board, 'Other card', $other, $other, now()->subDay());
        $unassigned = $this->card($board, 'Unassigned card', $other, null);

        Sanctum::actingAs($risa);

        $expected = [$assigned->id, $created->id];
        sort($expected);
        $this->assertSame($expected, $this->visibleCardIds($campaign, $board));

        $this->getJson("/api/campaigns/{$campaign->id}/stats")
            ->assertOk()
            ->assertJsonPath('total_tasks', 2);

        $this->getJson("/api/campaigns/{$campaign->id}/board-progress")
            ->assertOk()
            ->assertJsonPath('total', 2);

        $overdue = collect(
            $this->getJson("/api/campaigns/{$campaign->id}/overdue-tasks")->assertOk()->json('data')
        )->pluck('id')->all();
        sort($overdue);
        $this->assertSame($expected, $overdue);

        $this->getJson("/api/campaigns/{$campaign->id}/health")
            ->assertOk()
            ->assertJsonPath('overdue_tasks', 2);

        $this->getJson("/api/cards/{$assigned->id}")->assertOk();
        $this->getJson("/api/cards/{$created->id}")->assertOk();
        $this->getJson("/api/cards/{$otherCard->id}")->assertForbidden();
        $this->getJson("/api/cards/{$unassigned->id}")->assertForbidden();
    }

    public function test_campaign_owner_and_division_admin_still_see_all_cards(): void
    {
        [, , $owner, $campaign, $board] = $this->scenario();

        $this->card($board, 'Risa assigned', User::factory()->create(), $owner, now()->subDay());
        $this->card($board, 'Other card', $owner, null, now()->subDay());
        $this->card($board, 'Unassigned card', $owner, null);

        Sanctum::actingAs($owner);
        $this->assertCount(3, $this->visibleCardIds($campaign, $board));
        $this->getJson("/api/campaigns/{$campaign->id}/stats")
            ->assertOk()
            ->assertJsonPath('total_tasks', 3);

        $admin = $this->userIn($this->division, 'Admin DKV', User::ROLE_ADMIN);

        Sanctum::actingAs($admin);
        $this->assertCount(3, $this->visibleCardIds($campaign, $board));
        $this->getJson("/api/campaigns/{$campaign->id}/stats")
            ->assertOk()
            ->assertJsonPath('total_tasks', 3);
    }

    public function test_workspace_view_all_guest_still_sees_all_cards(): void
    {
        [, , , $campaign, $board] = $this->scenario();

        $this->card($board, 'Risa assigned', User::factory()->create(), null, now()->subDay());
        $this->card($board, 'Other card', User::factory()->create(), null, now()->subDay());
        $this->card($board, 'Unassigned card', User::factory()->create(), null);

        $guest = $this->userIn($this->division, 'Guest DKV', User::ROLE_USER);
        $campaign->workspace->members()->syncWithoutDetaching([
            $guest->id => [
                'access' => Workspace::ACCESS_VIEW_ALL,
                'source' => Workspace::SOURCE_MANUAL,
            ],
        ]);

        Sanctum::actingAs($guest);
        $this->assertCount(3, $this->visibleCardIds($campaign, $board));
    }

    public function test_board_update_response_only_returns_visible_cards(): void
    {
        [$risa, $other, , $campaign, $board] = $this->scenario();

        $assigned = $this->card($board, 'Risa assigned', $other, $risa, now()->subDay());
        $this->card($board, 'Other card', $other, $other, now()->subDay());

        Sanctum::actingAs($risa);

        $response = $this->putJson("/api/boards/{$board->id}", ['name' => 'Renamed'])
            ->assertOk();

        $ids = collect($response->json('data.cards'))->pluck('id')->all();

        $this->assertSame([$assigned->id], $ids);
    }

    public function test_assigned_card_is_readable_without_campaign_membership(): void
    {
        [$risa, $other, , $campaign, $board] = $this->scenario();

        $assigned = $this->card($board, 'Risa assigned', $other, $risa, now()->subDay());
        $campaign->members()->detach($risa->id);

        Sanctum::actingAs($risa);

        $this->getJson("/api/cards/{$assigned->id}")->assertOk();
        $this->getJson("/api/campaigns/{$campaign->id}/boards")->assertForbidden();
    }

    /**
     * @return array{0: User, 1: User, 2: User, 3: Campaign, 4: Board}
     */
    private function scenario(): array
    {
        $this->division = Division::create([
            'name' => 'DKV',
            'slug' => 'dkv-'.str()->random(6),
        ]);

        $owner = $this->userIn($this->division, 'Arviana', User::ROLE_USER);
        $risa = $this->userIn($this->division, 'Risa', User::ROLE_USER);
        $other = $this->userIn($this->division, 'Other', User::ROLE_USER);

        $workspace = Workspace::create([
            'division_id' => $this->division->id,
            'name' => 'Workspace 2026',
        ]);

        $campaign = Campaign::create([
            'workspace_id' => $workspace->id,
            'created_by' => $owner->id,
            'name' => 'Arviana 2026',
            'type' => 'group',
        ]);
        $campaign->members()->attach([$owner->id, $risa->id, $other->id]);

        $board = Board::create([
            'campaign_id' => $campaign->id,
            'name' => 'Todo',
            'type' => 'todo',
            'order' => 1,
        ]);

        return [$risa, $other, $owner, $campaign, $board];
    }

    private function userIn(Division $division, string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);
        $division->users()->attach($user->id, [
            'role' => in_array($role, [User::ROLE_MANAGER, User::ROLE_SPV, User::ROLE_ADMIN], true)
                ? 'admin'
                : 'member',
        ]);

        return $user;
    }

    private function card(
        Board $board,
        string $title,
        User $creator,
        ?User $assignee,
        mixed $dueDate = null
    ): Card {
        $card = Card::create([
            'board_id' => $board->id,
            'created_by' => $creator->id,
            'title' => $title,
            'status' => 'todo',
            'order' => 1,
            'due_date' => $dueDate,
        ]);

        if ($assignee) {
            $card->assignees()->attach($assignee->id);
        }

        return $card;
    }

    private function visibleCardIds(Campaign $campaign, Board $board): array
    {
        $fromBoards = collect(
            $this->getJson("/api/campaigns/{$campaign->id}/boards")
                ->assertOk()
                ->json('data')
        )->flatMap(fn ($item) => $item['cards'] ?? [])->pluck('id')->all();

        $fromBoardCards = collect(
            $this->getJson("/api/boards/{$board->id}/cards")
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();

        sort($fromBoards);
        sort($fromBoardCards);
        $this->assertSame($fromBoards, $fromBoardCards, 'Board list dan board cards harus konsisten.');

        return $fromBoards;
    }
}
